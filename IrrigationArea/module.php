<?php

declare(strict_types=1);

class IrrigationArea extends IPSModule
{
    private const MODE_MANUAL = 1;
    private const MODE_TIME = 2;
    private const MODE_AUTO = 3;
    private const MODULE_ID_ZONE = '{B69A3F87-2E64-4AA0-B67E-7D84587B8A11}';

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Enabled', true);
        $this->RegisterPropertyInteger('AreaNumber', 1);
        $this->RegisterPropertyInteger('Mode', self::MODE_MANUAL);
        $this->RegisterPropertyInteger('PauseBetweenZonesSeconds', 5);
        $this->RegisterPropertyInteger('MaxZones', 10);
        $this->RegisterPropertyInteger('ValveInstance', 0);
        $this->RegisterPropertyBoolean('MonitorValve', true);
        $this->RegisterPropertyInteger('ValveInstance2', 0);
        $this->RegisterPropertyBoolean('MonitorValve2', true);
        $this->RegisterPropertyString('ValveName1', 'Ventil 1');
        $this->RegisterPropertyString('ValveName2', 'Ventil 2');
        $this->RegisterAttributeString('RunValve', '');
        $this->RegisterAttributeInteger('ManualRunCircuit', 0);
        $this->RegisterTimer('ValveFeedbackTimer', 0, 'IRRA_SyncValveFeedback($_IPS[\'TARGET\']);');
        $this->RegisterTimer('ManualRunWatchdog', 0, 'IRRA_CheckManualRun($_IPS[\'TARGET\']);');
        $this->RegisterAttributeBoolean('ValveSelectionInitialized', false);
                $this->RegisterPropertyInteger('ValveLeadSeconds', 0);
        $this->RegisterPropertyInteger('ValveAfterrunSeconds', 0);

        $this->RegisterProfiles();

        $this->RegisterVariableBoolean('Enabled', 'Zone aktiv', '~Switch', 10);
        $this->EnableAction('Enabled');
        $this->RegisterVariableInteger('AreaNumber', 'Zonennummer', '', 20);
        $this->RegisterVariableInteger('Mode', 'Betriebsmodus', 'IRR.Mode', 30);
        $this->EnableAction('Mode');
        $this->RegisterVariableInteger('PauseBetweenZonesSeconds', 'Pause zwischen Kreisen', 'IRR.Seconds', 40);
        $this->EnableAction('PauseBetweenZonesSeconds');
        $this->RegisterVariableInteger('ValveLeadSeconds', 'Ventilvorlauf', 'IRR.SignedSeconds', 41);
        $this->EnableAction('ValveLeadSeconds');
        $this->RegisterVariableInteger('ValveAfterrunSeconds', 'Ventilnachlauf', 'IRR.SignedSeconds', 42);
        $this->EnableAction('ValveAfterrunSeconds');
        $this->RegisterVariableInteger('ValveSelection', 'Zonenventil', '', 44);
        $this->EnableAction('ValveSelection');
        $this->RegisterVariableBoolean('ValveActive', 'Zonenventil aktiv', '~Switch', 43);
        $this->RegisterVariableBoolean('AreaActive', 'Zone läuft', '~Switch', 50);
        $this->EnableAction('AreaActive');
        $this->RegisterVariableInteger('CurrentZone', 'Aktueller Kreis', '', 60);
        $this->RegisterVariableInteger('QueueCount', 'Wartende Kreise', '', 70);
        $this->RegisterVariableString('DecisionText', 'Zonenstatus', '', 80);
        $this->RegisterVariableString('LastAction', 'Letzte 10 Aktionen', '~HTMLBox', 90);
        $this->RegisterVariableString('ZoneOverview', 'Kreisübersicht', '~HTMLBox', 100);

        $this->RegisterAttributeString('CircuitCommandsPersistent', '{}');
        $this->RegisterTimer('CircuitCommandTimer', 0, 'IRRA_ProcessCircuitCommands($_IPS[\'TARGET\']);');
        $this->RegisterTimer('StopCurrentZoneTimer', 0, 'IRRA_FinishCurrentZone($_IPS[\'TARGET\']);');
        $this->RegisterTimer('StartNextZoneTimer', 0, 'IRRA_StartNextZone($_IPS[\'TARGET\']);');
        $this->RegisterTimer('ValveOffTimer', 0, 'IRRA_CloseValve($_IPS[\'TARGET\']);');
        $this->RegisterTimer('ValveDelayedStartTimer', 0, 'IRRA_OpenValveDelayed($_IPS[\'TARGET\']);');
        $this->RegisterTimer('AreaFinishTimer', 0, 'IRRA_CompleteAreaAfterValve($_IPS[\'TARGET\']);');

        $this->RegisterTimer('StructureRefreshTimer', 0, 'IRRA_RefreshStructureAfterUpdate($_IPS[\'TARGET\']);');

        $this->SetBuffer('Queue', json_encode([]));
        $this->SetBuffer('CurrentZoneID', '0');
        $this->SetBuffer('LastActionLog', json_encode([]));
        $this->SetBuffer('StartedFromMaster', '0');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $mode = $this->ReadPropertyInteger('Mode');
        if (!in_array($mode, [self::MODE_MANUAL, self::MODE_TIME, self::MODE_AUTO], true)) {
            IPS_SetProperty($this->InstanceID, 'Mode', self::MODE_MANUAL);
            IPS_ApplyChanges($this->InstanceID);
            return;
        }

        $this->SetValue('Enabled', $this->ReadPropertyBoolean('Enabled'));
        $this->SetValue('AreaNumber', $this->ReadPropertyInteger('AreaNumber'));
        $this->SetValue('Mode', $mode);
        $this->SetValue('PauseBetweenZonesSeconds', $this->ReadPropertyInteger('PauseBetweenZonesSeconds'));
        $this->SetValue('ValveLeadSeconds', $this->ReadPropertyInteger('ValveLeadSeconds'));
        $this->SetValue('ValveAfterrunSeconds', $this->ReadPropertyInteger('ValveAfterrunSeconds'));

        $profile = 'IRR.Valve.' . $this->InstanceID;
        if (!IPS_VariableProfileExists($profile)) { IPS_CreateVariableProfile($profile, VARIABLETYPE_INTEGER); }
        // Remove stale associations before rebuilding the available choices.
        foreach (IPS_GetVariableProfile($profile)['Associations'] as $association) {
            IPS_SetVariableProfileAssociation($profile, $association['Value'], '', '', -1);
        }
        // Association-only profile: no numeric range with unconfigured choices.
        IPS_SetVariableProfileValues($profile, 0, 0, 0);
        IPS_SetVariableProfileAssociation($profile, 0, 'Aus', '', -1);
        foreach ([1, 2] as $n) {
            if ($this->ValveInstance($n) > 0) {
                $name = trim($this->ReadPropertyString('ValveName' . $n));
                IPS_SetVariableProfileAssociation($profile, $n, $name !== '' ? $name : 'Ventil ' . $n, '', -1);
            }
        }
        IPS_SetVariableCustomProfile($this->GetIDForIdent('ValveSelection'), $profile);
        if (!$this->ReadAttributeBoolean('ValveSelectionInitialized')) {
            if ((int)$this->GetValue('ValveSelection') === 0) {
                $this->SetValue('ValveSelection', $this->ValveInstance(1) ? 1 : ($this->ValveInstance(2) ? 2 : 0));
            }
            $this->WriteAttributeBoolean('ValveSelectionInitialized', true);
        }
        $this->SetValue('ValveSelection', $this->SelectedValve());
        $this->MaintainWeekplan('ScheduleTimer', 'Zeitsteuerung');
        $this->MaintainWeekplan('ScheduleAuto', 'Automatik');
        $this->UpdateWeekplanVisibility();

        $this->SyncValveFeedback();
        $this->SetTimerInterval('ValveFeedbackTimer', 2000);
        $this->RefreshZones();
        $this->UpdateStatus();
        $lastActionID = @$this->GetIDForIdent('LastAction');
        if ($lastActionID !== false) {
            IPS_SetHidden($lastActionID, true);
        }
        $this->UpdateVariableVisibility();
        // Nach Modulupdates sind Kindmodule unter Umstaenden noch nicht geladen.
        $this->SetBuffer('StructureRefreshAttempts', '0');
        $this->SetTimerInterval('StructureRefreshTimer', 2000);
    }

    // Nach einem Modulupdate verzögert erneut erkennen, damit die Kindmodule
    // ihre generierten Funktionen und Eigenschaften bereits bereitgestellt haben.
    public function RefreshStructureAfterUpdate(): void
    {
        $this->SetTimerInterval('StructureRefreshTimer', 0);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->SetTimerInterval('StructureRefreshTimer', 2000);
            return;
        }

        $this->RefreshZones();
        $attempt = (int)$this->GetBuffer('StructureRefreshAttempts') + 1;
        $this->SetBuffer('StructureRefreshAttempts', (string)$attempt);

        // Maximal 5 Nachpruefungen; vorhandene Objekte werden nicht geloescht.
        if (count($this->GetZones()) === 0 && $attempt < 5) {
            $this->SetTimerInterval('StructureRefreshTimer', 2000);
        }
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $rows = [];
        foreach ($this->GetZones() as $childID) {
            $rows[] = [
                'number' => $this->GetZoneNumberSafe($childID),
                'name' => IPS_GetName($childID),
                'id' => $childID
            ];
        }
        $form['actions'][] = [
            'type' => 'List',
            'caption' => 'Erkannte Kreise (' . count($rows) . ')',
            'name' => 'DetectedChildren',
            'rowCount' => max(1, count($rows)),
            'add' => false,
            'delete' => false,
            'columns' => [
                ['caption' => 'Nr.', 'name' => 'number', 'width' => '70px'],
                ['caption' => 'Name', 'name' => 'name', 'width' => 'auto'],
                ['caption' => 'Objekt-ID', 'name' => 'id', 'width' => '100px']
            ],
            'values' => $rows
        ];
        // Die Hinweise bleiben unterhalb der dynamischen Übersichten.
        $last = array_pop($form['actions']);
        $overview = array_pop($form['actions']);
        $license = array_pop($form['actions']);
        $form['actions'][] = $last;
        $form['actions'][] = $license;
        $form['actions'][] = $overview;
        return json_encode($form, JSON_UNESCAPED_UNICODE);
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Enabled':
                IPS_SetProperty($this->InstanceID, 'Enabled', (bool)$Value);
                IPS_ApplyChanges($this->InstanceID);
                $this->UpdateVariableVisibility();
                break;
            case 'Mode':
                $mode = (int)$Value;
                if (!in_array($mode, [self::MODE_MANUAL, self::MODE_TIME, self::MODE_AUTO], true)) {
                    $mode = self::MODE_MANUAL;
                }
                IPS_SetProperty($this->InstanceID, 'Mode', $mode);
                IPS_ApplyChanges($this->InstanceID);
                break;
            case 'PauseBetweenZonesSeconds':
                IPS_SetProperty($this->InstanceID, 'PauseBetweenZonesSeconds', max(0, (int)$Value));
                IPS_ApplyChanges($this->InstanceID);
                break;
            case 'ValveSelection':
                if (((int)$Value === 0 || (in_array((int)$Value, [1, 2], true) && $this->ValveInstance((int)$Value) > 0))) {
                    $this->SetValue('ValveSelection', (int)$Value);
                }
                break;
            case 'ValveLeadSeconds':
                IPS_SetProperty($this->InstanceID, 'ValveLeadSeconds', max(-3600, min(3600, (int)$Value)));
                IPS_ApplyChanges($this->InstanceID);
                break;
            case 'ValveAfterrunSeconds':
                IPS_SetProperty($this->InstanceID, 'ValveAfterrunSeconds', max(-3600, min(3600, (int)$Value)));
                IPS_ApplyChanges($this->InstanceID);
                break;
            case 'AreaActive':
                if ((bool)$Value) {
                    if ($this->IsAnotherAreaOrZoneActiveGlobally()) {
                        $this->WriteLog('Start blockiert: Eine andere Zone oder ein anderer Kreis läuft bereits');
                        $this->SetValue('AreaActive', false);
                        return;
                    }

                    $this->StartArea(false);
                } else {
                    $this->StopArea(false);
                }
                break;
            case 'CreateZone':
                $this->CreateZone();
                break;
            default:
                throw new Exception('Unbekannte Aktion: ' . $Ident);
        }
    }

    public function CreateZone(): void
    {
        $zones = $this->GetZones();
        $maxZones = max(1, min(10, $this->ReadPropertyInteger('MaxZones')));
        if (count($zones) >= $maxZones) {
            $this->WriteLog('Maximale Kreisanzahl erreicht');
            return;
        }
        $used = [];
        foreach ($zones as $zoneID) {
            if (function_exists('IRRZ_UpdateVariableVisibility')) {
                IRRZ_UpdateVariableVisibility($zoneID);
            }
            $number = $this->GetZoneNumberSafe($zoneID);
            if ($number > 0) {
                $used[] = $number;
            }
        }
        $number = 1;
        while (in_array($number, $used, true) && $number <= $maxZones) {
            $number++;
        }
        if ($number > $maxZones) {
            $this->WriteLog('Keine freie Kreisnummer gefunden');
            return;
        }
        $zoneID = IPS_CreateInstance(self::MODULE_ID_ZONE);
        IPS_SetParent($zoneID, $this->InstanceID);
        IPS_SetName($zoneID, 'Kreis ' . $number);
        IPS_SetPosition($zoneID, 1000 + $number);
        IPS_SetProperty($zoneID, 'ZoneNumber', $number);
        IPS_ApplyChanges($zoneID);
        $this->RefreshZones();
        $this->WriteLog('Kreis ' . $number . ' angelegt');
    }

    private function UpdateVariableVisibility(): void
    {
        $enabled = $this->ReadPropertyBoolean('Enabled');

        $alwaysVisible = [
            'Enabled',
            'AreaNumber'
        ];

        $areaVariables = [
            'Enabled',
            'AreaNumber',
            'Mode',
            'PauseBetweenZonesSeconds',
            'ValveLeadSeconds',
            'ValveAfterrunSeconds',
            'ValveActive',
            'ValveSelection',
            'AreaActive',
            'CurrentZone',
            'QueueCount',
            'DecisionText',
            'LastAction',
            'ZoneOverview'
        ];

        foreach ($areaVariables as $ident) {
            $id = @$this->GetIDForIdent($ident);
            if ($id === false || $id <= 0 || !@IPS_ObjectExists($id)) {
                continue;
            }

            $hide = !$enabled && !in_array($ident, $alwaysVisible, true);

            if (in_array($ident, ['ValveLeadSeconds', 'ValveAfterrunSeconds', 'ValveActive'], true)) {
                $hide = $hide || (!$this->ValveInstance(1) && !$this->ValveInstance(2));
            }

            if ($ident === 'ValveSelection') { $hide = !$this->ValveInstance(1) && !$this->ValveInstance(2); }
            if (in_array($ident, ['LastAction', 'ZoneOverview'], true)) {
                $hide = true;
            }

            IPS_SetHidden($id, $hide);
        }

        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childID) {
            if (!@IPS_ObjectExists($childID)) {
                continue;
            }

            if (@IPS_InstanceExists($childID)) {
                $child = IPS_GetInstance($childID);
                if (strcasecmp($child['ModuleInfo']['ModuleID'], '{B69A3F87-2E64-4AA0-B67E-7D84587B8A11}') === 0) {
                    IPS_SetHidden($childID, false);
                    if (function_exists('IRRZ_UpdateVariableVisibility')) {
                        IRRZ_UpdateVariableVisibility($childID);
                    }
                }
            }
        }

        $timerID = @$this->GetIDForIdent('ScheduleTimer');
        if ($timerID !== false && @IPS_ObjectExists($timerID)) {
            IPS_SetHidden($timerID, !$enabled || $this->ReadPropertyInteger('Mode') !== self::MODE_TIME);
        }

        $autoID = @$this->GetIDForIdent('ScheduleAuto');
        if ($autoID !== false && @IPS_ObjectExists($autoID)) {
            IPS_SetHidden($autoID, !$enabled || $this->ReadPropertyInteger('Mode') !== self::MODE_AUTO);
        }
    }

    public function RefreshZones(): void
    {
        $overviewID = @$this->GetIDForIdent('ZoneOverview');
        if ($overviewID > 0 && IPS_VariableExists($overviewID)) {
            IPS_SetHidden($overviewID, true);
        }
        $zones = $this->GetZones();
        $parts = [];
        foreach ($zones as $zoneID) {
            if (function_exists('IRRZ_UpdateVariableVisibility')) {
                IRRZ_UpdateVariableVisibility($zoneID);
            }
            $number = $this->GetZoneNumberSafe($zoneID);
            if ($number > 0) {
                @IPS_SetPosition($zoneID, 1000 + $number);
            }
            $name = @IPS_GetName($zoneID);
            $standardName = 'Kreis ' . $number;
            $parts[] = ($name === $standardName || $name === '') ? 'Kreis ' . $number . ' (#' . $zoneID . ')' : 'Kreis ' . $number . ' - ' . $name . ' (#' . $zoneID . ')';
        }
        $this->SetValue('ZoneOverview', $this->RenderOverviewHtml($parts, 'Keine Kreise in dieser Zone gefunden'));
        $this->SetValue('QueueCount', count($this->GetQueue()));
        $this->UpdateStatus();
    }

    public function StartArea(bool $FromMaster = false, int $ManualCircuit = 0): void
    {
      if (!$FromMaster && $this->IsAnotherAreaOrZoneActiveGlobally()) {
            $this->WriteLog('Start blockiert: Eine andere Zone oder ein anderer Kreis läuft bereits');
            $this->SetValue('AreaActive', false);
            return;
        }
        $this->SetBuffer('StartedFromMaster', $FromMaster ? '1' : '0');
        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->WriteLog('Zone deaktiviert - Start ignoriert');
            if ($FromMaster) { $this->NotifyMasterFinished(); }
            return;
        }
        if ($this->GetValue('AreaActive')) {
            $this->WriteLog('Zone läuft bereits - Start ignoriert');
            return;
        }
        $automatic = $this->ReadPropertyInteger('Mode') === self::MODE_AUTO;
        $zones = $ManualCircuit > 0 ? (in_array($ManualCircuit, $this->GetZones(), true) && IRRZ_IsEnabled($ManualCircuit) ? [$ManualCircuit] : []) : $this->GetRunnableZones($automatic);
        if (count($zones) === 0) {
            $this->WriteLog('Keine Kreise zum Bewässern');
            $this->SetValue('AreaActive', false);
            $this->SetQueue([]);
            if ($FromMaster) { $this->NotifyMasterFinished(); }
            return;
        }
        $selected = $this->SelectedValve();
        $target = $this->ValveTarget($selected);
        $other = $selected === 0 ? 0 : $this->ValveTarget(3 - $selected);
        if (($this->ValveInstance($selected) && !$target) || ($this->ValveInstance(3 - $selected) && !$other) || ($target && $target === $other)) {
            $this->WriteLog('Start blockiert: Zonenventile ungültig oder identisch');
            if ($FromMaster) { $this->NotifyMasterFinished(); }
            return;
        }
        if ($other && (bool)GetValue($other)) {
            $this->SwitchValve($other, false, 3 - $selected);
            if ((bool)GetValue($other)) {
                $this->WriteLog('Start blockiert: anderes Zonenventil noch EIN');
                if ($FromMaster) { $this->NotifyMasterFinished(); }
                return;
            }
        }
        $this->WriteAttributeString('RunValve', json_encode(['target' => $target, 'number' => $selected]));
         $this->SetBuffer('ManualCircuit', (string)$ManualCircuit);
        $this->WriteAttributeInteger('ManualRunCircuit', $ManualCircuit);
        $this->SetQueue($zones);
        $this->SetBuffer('CurrentZoneID', '0');
        $this->SetValue('AreaActive', true);
        $this->SetValue('CurrentZone', 0);
        $this->SetValue('QueueCount', count($zones));
        $this->WriteLog('Zone startet mit ' . count($zones) . ' Kreis(en)');
        $this->SetTimerInterval('ValveOffTimer', 0);
        $this->SetTimerInterval('AreaFinishTimer', 0);
        $this->SetTimerInterval('ValveDelayedStartTimer', 0);
        $lead = $target ? $this->ReadPropertyInteger('ValveLeadSeconds') : 0;
        if ($lead >= 0) {
            $this->SetValveState(true);
            $this->SetTimerInterval('StartNextZoneTimer', max(100, $lead * 1000));
        } else {
            // Negativ: ersten Kreis sofort starten, Ventil danach öffnen.
            $this->SetTimerInterval('StartNextZoneTimer', 100);
            $this->SetTimerInterval('ValveDelayedStartTimer', -$lead * 1000);
        }
    }

    // WebFront-Aufrufe dürfen nicht synchron in den aufrufenden Kreis zurückrufen.
    public function RequestCircuitCommand(int $CircuitID, bool $State): void
    {
        if ($CircuitID <= 0 || !IPS_InstanceExists($CircuitID) || IPS_GetParent($CircuitID) !== $this->InstanceID) { return; }
        $commands = json_decode($this->ReadAttributeString('CircuitCommandsPersistent'), true);
        if (!is_array($commands)) { $commands = []; }
        $commands[$CircuitID] = $State;
        $this->WriteAttributeString('CircuitCommandsPersistent', json_encode($commands));
        $this->SetTimerInterval('CircuitCommandTimer', 100);
    }

    public function ProcessCircuitCommands(): void
    {
        $this->SetTimerInterval('CircuitCommandTimer', 0);
        $commands = json_decode($this->ReadAttributeString('CircuitCommandsPersistent'), true);
        $this->WriteAttributeString('CircuitCommandsPersistent', '{}');
        if (!is_array($commands)) { return; }
        // AUS zuerst abarbeiten.
        foreach ($commands as $id => $state) {
            if (!$state) { $this->StopManualCircuit((int)$id); }
        }
        foreach ($commands as $id => $state) {
            if ($state && !$this->GetValue('AreaActive')) { $this->StartArea(false, (int)$id); }
        }
    }

    public function StopManualCircuit(int $CircuitID): void
    {
        if ($this->ReadAttributeInteger('ManualRunCircuit') === $CircuitID) {
            $this->StopArea(false);
            return;
        }
        // Auch einen durch Zeitsteuerung oder Automatik laufenden Kreis stoppen.
        if ((int)$this->GetBuffer('CurrentZoneID') === $CircuitID) {
            $this->FinishCurrentZone();
            return;
        }
        $queue = $this->GetQueue();
        if (in_array($CircuitID, $queue, true)) {
            $this->SetQueue(array_values(array_diff($queue, [$CircuitID])));
            $this->SetValue('QueueCount', count($this->GetQueue()));
        }
        // Auch nach Modulupdate oder verlorenem Laufpuffer einen aktiven Kreis stoppen.
        $activeID = @IPS_GetObjectIDByIdent('ZoneActive', $CircuitID);
        if ($activeID && GetValue($activeID)) {
            $current = (int)$this->GetBuffer('CurrentZoneID');
            if ($current === 0) {
                $this->SetTimerInterval('StartNextZoneTimer', 0);
                $this->SetTimerInterval('ValveDelayedStartTimer', 0);
                $this->SetQueue([]);
                $this->SetBuffer('CurrentZoneID', (string)$CircuitID);
                $this->SetBuffer('ManualCircuit', (string)$CircuitID);
                $this->WriteAttributeInteger('ManualRunCircuit', $CircuitID);
                $this->FinishCurrentZone();
            } else {
                IRRZ_StopZone($CircuitID, true);
            }
        }
    }

    private function StopManualPumpSafely(): void
    {
        try {
            IRR_StopPumpFromZone(IPS_GetParent($this->InstanceID));
        } catch (Throwable $e) {
            $this->SendDebug('Pumpenstopp', $e->getMessage(), 0);
        }

    }

    public function StopArea(bool $FromMaster = false): void
    {
        if ($this->ReadAttributeInteger('ManualRunCircuit') > 0) {
            $this->FinishManualRun();
            return;
        }
        $this->SetTimerInterval('ValveDelayedStartTimer', 0);
        $this->SetTimerInterval('ValveOffTimer', 0);
        $this->SetTimerInterval('AreaFinishTimer', 0);
        $this->SetValveState(false);
        $this->WriteAttributeString('RunValve', '');
        $this->SetTimerInterval('StartNextZoneTimer', 0);
        $this->SetTimerInterval('StopCurrentZoneTimer', 0);
        $currentZoneID = (int)$this->GetBuffer('CurrentZoneID');
        if ($currentZoneID > 0 && @IPS_InstanceExists($currentZoneID)) {
            @IRRZ_StopZone($currentZoneID, true);
        }
        $this->SetQueue([]);
        $this->SetBuffer('CurrentZoneID', '0');
        $this->SetBuffer('StartedFromMaster', '0');
        $this->SetBuffer('FinishNotifyMaster', '0');
        $this->SetValue('AreaActive', false);
        $this->SetValue('CurrentZone', 0);
        $this->SetValue('QueueCount', 0);
        $this->WriteLog('Zone gestoppt');
    }

    public function StartNextZone(): void
    {
        $this->SetTimerInterval('StartNextZoneTimer', 0);
        $master = @IPS_GetParent($this->InstanceID);
        if ($master > 0 && function_exists('IRR_HasPendingOffChecks') && @IRR_HasPendingOffChecks($master)) {
            $this->SetTimerInterval('StartNextZoneTimer', 1000);
            return;
        }
        if (!$this->GetValue('AreaActive')) { return; }
        $queue = $this->GetQueue();
        if (count($queue) === 0) {
            $this->FinishArea();
            return;
        }
        $zoneID = array_shift($queue);
        $this->SetQueue($queue);
        $this->SetBuffer('CurrentZoneID', (string)$zoneID);
        if (!@IPS_InstanceExists($zoneID)) {
            $this->WriteLog('Kreis existiert nicht mehr - überspringe');
            $this->SetTimerInterval('StartNextZoneTimer', 100);
            return;
        }
        $duration = $this->GetDurationMinutesSafe($zoneID);
        $number = $this->GetZoneNumberSafe($zoneID);
        if ($duration <= 0) {
            $this->WriteLog('Kreis ' . $number . ' hat keine gültige Dauer - übersprungen');
            $this->SetTimerInterval('StartNextZoneTimer', 100);
            return;
        }
        $this->SetValue('CurrentZone', $number);
        $this->SetValue('QueueCount', count($queue));
        $this->WriteLog('Starte Kreis ' . $number . ' für ' . $duration . ' Minute(n)');
        if ($this->ReadAttributeInteger('ManualRunCircuit') > 0) {
            IRR_StartPumpFromZone($master);
        }
        @IRRZ_StartZone($zoneID, true);
        if ($this->ReadAttributeInteger('ManualRunCircuit') > 0) {
            $this->SetTimerInterval('ManualRunWatchdog', 1000);
        }
        $this->SetTimerInterval('StopCurrentZoneTimer', $duration * 60 * 1000);
        if (count($queue) === 0 && $this->RunHasValve() && $this->ReadPropertyInteger('ValveAfterrunSeconds') < 0) {
            $early = -$this->ReadPropertyInteger('ValveAfterrunSeconds');
            $this->SetTimerInterval('ValveOffTimer', max(100, ($duration * 60 - $early) * 1000));
        }
    }

    public function FinishCurrentZone(): void
    {
        $this->SetTimerInterval('StopCurrentZoneTimer', 0);
        if ($this->ReadAttributeInteger('ManualRunCircuit') > 0) {
            $this->FinishManualRun();
            return;
        }
        $currentZoneID = (int)$this->GetBuffer('CurrentZoneID');
        if ($currentZoneID > 0 && @IPS_InstanceExists($currentZoneID)) {
            @IRRZ_StopZone($currentZoneID, true);
            $this->WriteLog('Kreis ' . $this->GetZoneNumberSafe($currentZoneID) . ' beendet');
        }
        $this->SetBuffer('CurrentZoneID', '0');
        $queue = $this->GetQueue();
        if (count($queue) === 0) {
            $this->FinishArea();
            return;
        }
        $pauseSeconds = max(0, $this->ReadPropertyInteger('PauseBetweenZonesSeconds'));
        $this->SetTimerInterval('StartNextZoneTimer', max(100, $pauseSeconds * 1000));
    }

    public function CheckManualRun(): void
    {
        $id = $this->ReadAttributeInteger('ManualRunCircuit');
        if ($id <= 0) {
            $this->SetTimerInterval('ManualRunWatchdog', 0);
            return;
        }
        $active = @IPS_GetObjectIDByIdent('ZoneActive', $id);
        if (!$active || !IPS_VariableExists($active) || !GetValue($active)) {
            $this->FinishManualRun();
        }
    }

    private function FinishManualRun(): void
    {
        $id = $this->ReadAttributeInteger('ManualRunCircuit');
        $this->SetTimerInterval('ManualRunWatchdog', 0);
        foreach (['StartNextZoneTimer', 'StopCurrentZoneTimer', 'ValveDelayedStartTimer', 'ValveOffTimer', 'AreaFinishTimer'] as $timer) {
            $this->SetTimerInterval($timer, 0);
        }
        $this->SetQueue([]);
        $this->StopManualPumpSafely();
        try {
            if ($id > 0 && IPS_InstanceExists($id)) { IRRZ_StopZone($id, true); }
        } catch (Throwable $e) {
            $this->WriteLog('Manueller Kreisstopp: ' . $e->getMessage());
        } finally {
            $this->WriteAttributeInteger('ManualRunCircuit', 0);
            $this->SetBuffer('ManualCircuit', '0');
            $this->FinishArea();
        }
    }

    private function FinishArea(): void
    {
        $fromMaster = $this->GetBuffer('StartedFromMaster') === '1';
        $this->SetTimerInterval('StartNextZoneTimer', 0);
        $this->SetTimerInterval('StopCurrentZoneTimer', 0);
        $this->SetQueue([]);
        $this->SetBuffer('CurrentZoneID', '0');
        $this->SetBuffer('StartedFromMaster', '0');
        $this->SetBuffer('FinishNotifyMaster', $fromMaster ? '1' : '0');
        $this->SetValue('CurrentZone', 0);
        $this->SetValue('QueueCount', 0);
        $this->WriteLog('Zone abgeschlossen');
        $afterrun = $this->RunHasValve() ? max(0, $this->ReadPropertyInteger('ValveAfterrunSeconds')) : 0;
        if ($afterrun > 0) {
            $this->SetTimerInterval('AreaFinishTimer', $afterrun * 1000);
        } else {
            $this->CompleteAreaAfterValve();
        }
    }

    public function CompleteAreaAfterValve(): void
    {
        $this->SetTimerInterval('ValveDelayedStartTimer', 0);
        $this->SetTimerInterval('AreaFinishTimer', 0);
        $this->SetTimerInterval('ValveOffTimer', 0);
        $this->SetValveState(false);
        $this->WriteAttributeString('RunValve', '');
        $this->SetValue('AreaActive', false);
        if ($this->GetBuffer('FinishNotifyMaster') === '1') {
            $this->SetBuffer('FinishNotifyMaster', '0');
            $this->NotifyMasterFinished();
        }
    }

    public function OpenValveDelayed(): void
    {
        $this->SetTimerInterval('ValveDelayedStartTimer', 0);
        if ($this->GetValue('AreaActive')) {
            $this->SetValveState(true);
        }
    }

    public function CloseValve(): void
    {
        $this->SetTimerInterval('ValveOffTimer', 0);
        $this->SetValveState(false);
    }

    private function ValveInstance(int $number): int
    {
        if (!in_array($number, [1, 2], true)) { return 0; }
        $id = $this->ReadPropertyInteger($number === 2 ? 'ValveInstance2' : 'ValveInstance');
        return $id > 0 && IPS_InstanceExists($id) ? $id : 0;
    }

    private function SelectedValve(): int
    {
        $n = (int)$this->GetValue('ValveSelection');
        if ($n === 0) { return 0; }
        return $this->ValveInstance($n) ? $n : ($this->ValveInstance(3 - $n) ? 3 - $n : 0);
    }

    private function ValveTarget(int $number): int
    {
        $instance = $this->ValveInstance($number);
        if (!$instance) { return 0; }
        foreach (IPS_GetChildrenIDs($instance) as $id) {
            if (!IPS_VariableExists($id)) { continue; }
            $v = IPS_GetVariable($id);
            if ($v['VariableType'] === VARIABLETYPE_BOOLEAN && ($v['VariableAction'] > 0 || $v['VariableCustomAction'] > 0)) { return $id; }
        }
        return 0;
    }

    private function RunHasValve(): bool
    {
        $run = json_decode($this->ReadAttributeString('RunValve'), true);
        return (int)($run['target'] ?? 0) > 0;
    }

    private function SetValveState(bool $state): void
    {
        $run = json_decode($this->ReadAttributeString('RunValve'), true);
        $number = (int)($run['number'] ?? $this->SelectedValve());
        $target = (int)($run['target'] ?? $this->ValveTarget($number));
        if ($target && IPS_VariableExists($target)) {
            $this->SwitchValve($target, $state, $number);
        }
        $this->SyncValveFeedback();
    }

    public function SyncValveFeedback(): void
    {
        $run = json_decode($this->ReadAttributeString('RunValve'), true);
        $targets = [$this->ValveTarget(1), $this->ValveTarget(2), (int)($run['target'] ?? 0)];
        $active = false;
        foreach (array_unique($targets) as $target) {
            if ($target > 0 && IPS_VariableExists($target) && (bool)GetValue($target)) {
                $active = true;
            }
        }
        if ((bool)$this->GetValue('ValveActive') !== $active) {
            $this->SetValue('ValveActive', $active);
        }
    }

    private function SwitchValve(int $target, bool $state, int $number): void
    {
        try { RequestAction($target, $state); }
        catch (Throwable $e) { $this->WriteLog('Ventil ' . $number . ': ' . $e->getMessage()); }
        $master = IPS_GetParent($this->InstanceID);
        if ($master > 0 && function_exists('IRR_RegisterActuatorCheck')) {
            IRR_RegisterActuatorCheck($master, $target, $state,
                'Zone ' . $this->ReadPropertyInteger('AreaNumber') . ' Ventil ' . $number,
                $this->ReadPropertyBoolean($number === 2 ? 'MonitorValve2' : 'MonitorValve'));
        }
    }

    private function NotifyMasterFinished(): void
    {
        $parentID = @IPS_GetParent($this->InstanceID);
        if ($parentID > 0 && @IPS_InstanceExists($parentID) && function_exists('IRR_FinishCurrentArea')) {
            @IRR_FinishCurrentArea($parentID);
        }
    }

    public function IsEnabled(): bool { return $this->ReadPropertyBoolean('Enabled'); }
    public function GetAreaNumber(): int { return $this->ReadPropertyInteger('AreaNumber'); }

    private function IsAnotherAreaOrZoneActiveGlobally(): bool
    {
        $masterID = @IPS_GetParent($this->InstanceID);

        if ($masterID <= 0 || !@IPS_ObjectExists($masterID)) {
            return false;
        }

        foreach (IPS_GetChildrenIDs($masterID) as $areaID) {
            if (!@IPS_InstanceExists($areaID)) {
                continue;
            }

            if ($areaID !== $this->InstanceID) {
                $areaActiveID = @IPS_GetObjectIDByIdent('AreaActive', $areaID);
                if ($areaActiveID !== false && $areaActiveID > 0 && @IPS_VariableExists($areaActiveID)) {
                    if ((bool)@GetValue($areaActiveID)) {
                        return true;
                    }
                }
            }

            foreach (IPS_GetChildrenIDs($areaID) as $zoneID) {
                if (!@IPS_InstanceExists($zoneID)) {
                    continue;
                }

                $zoneActiveID = @IPS_GetObjectIDByIdent('ZoneActive', $zoneID);
                if ($zoneActiveID === false || $zoneActiveID <= 0 || !@IPS_VariableExists($zoneActiveID)) {
                    continue;
                }

                if ((bool)@GetValue($zoneActiveID)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function GetZones(): array
    {
        $maxZones = max(1, min(10, $this->ReadPropertyInteger('MaxZones')));
        $zones = [];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childID) {
            if (!@IPS_InstanceExists($childID)) { continue; }
            $instance = IPS_GetInstance($childID);
            if (strtoupper($instance['ModuleInfo']['ModuleID'] ?? '') !== strtoupper(self::MODULE_ID_ZONE)) { continue; }
            $number = $this->GetZoneNumberSafe($childID);
            if ($number < 1 || $number > $maxZones) { continue; }
            $zones[$number . '_' . $childID] = $childID;
        }
        ksort($zones, SORT_NATURAL);
        return array_values($zones);
    }

    private function GetRunnableZones(bool $automatic): array
    {
        $result = [];
        foreach ($this->GetZones() as $zoneID) {
            if (function_exists('IRRZ_IsEnabled') && !@IRRZ_IsEnabled($zoneID)) { continue; }
            if ($automatic) {
                @IRRZ_RefreshValues($zoneID);
                if (function_exists('IRRZ_ShouldWater') && !@IRRZ_ShouldWater($zoneID)) { continue; }
            }
            $result[] = $zoneID;
        }
        return $result;
    }

    private function GetQueue(): array
    {
        $queue = json_decode($this->GetBuffer('Queue'), true);
        return is_array($queue) ? array_values(array_map('intval', $queue)) : [];
    }

    private function SetQueue(array $queue): void
    {
        $queue = array_values(array_map('intval', $queue));
        $this->SetBuffer('Queue', json_encode($queue));
        $this->SetValue('QueueCount', count($queue));
    }

    private function GetZoneNumberSafe(int $zoneID): int
    {
        try {
            if (function_exists('IRRZ_GetZoneNumber')) {
                $number = @IRRZ_GetZoneNumber($zoneID);
                if (is_int($number)) { return $number; }
            }
            if (@IPS_InstanceExists($zoneID)) {
                $number = @IPS_GetProperty($zoneID, 'ZoneNumber');
                if (is_numeric($number)) { return (int)$number; }
            }
        } catch (Throwable $e) {}
        return 0;
    }

    private function GetDurationMinutesSafe(int $zoneID): int
    {
        try {
            if (function_exists('IRRZ_GetDurationMinutes')) {
                $duration = @IRRZ_GetDurationMinutes($zoneID);
                if (is_int($duration)) { return max(1, min(120, $duration)); }
            }
            if (@IPS_InstanceExists($zoneID)) {
                $duration = @IPS_GetProperty($zoneID, 'Duration');
                if (is_numeric($duration)) { return max(1, min(120, (int)$duration)); }
            }
        } catch (Throwable $e) {}
        return 0;
    }

    private function WriteLog(string $message): void
    {
        $masterID = @IPS_GetParent($this->InstanceID);
        $areaNumber = $this->ReadPropertyInteger('AreaNumber');

        $prefix = 'Zone ' . $areaNumber . ': ';

        if ($masterID > 0 && @IPS_InstanceExists($masterID) && function_exists('IRR_AddActionLog')) {
            @IRR_AddActionLog($masterID, $prefix . $message);
        }

        $this->SetValue('DecisionText', $message);
        IPS_LogMessage('IRRA[' . $this->InstanceID . ']', $message);
    }

    private function RenderLastActionHtml(array $entries): string
    {
        $html = '<div style="font-family:Tahoma, Arial, sans-serif; font-size:12px; line-height:1.35; text-align:right;">';
        foreach ($entries as $entry) {
            $time = htmlspecialchars((string)($entry['time'] ?? ''), ENT_QUOTES, 'UTF-8');
            $message = htmlspecialchars((string)($entry['message'] ?? ''), ENT_QUOTES, 'UTF-8');
            $html .= '<div><span style="color:#4da6ff; font-weight:bold;">' . $time . '</span><span style="color:#ffffff;"> &ndash; ' . $message . '</span></div>';
        }
        return $html . '</div>';
    }

    private function RenderOverviewHtml(array $parts, string $empty): string
    {
        $style = $this->GetHtmlStyleFromMaster();

        $fontFamily  = htmlspecialchars((string)($style['fontFamily'] ?? 'Tahoma'), ENT_QUOTES, 'UTF-8');
        $fontSize    = max(8, min(40, (int)($style['fontSize'] ?? 12)));
        $accentColor = htmlspecialchars((string)($style['accentColor'] ?? '#4da6ff'), ENT_QUOTES, 'UTF-8');
        $textColor   = htmlspecialchars((string)($style['textColor'] ?? '#ffffff'), ENT_QUOTES, 'UTF-8');

        $html = '<div style="font-family:' . $fontFamily . ', Arial, sans-serif; font-size:' . $fontSize . 'px; line-height:1.35; text-align:right;">';

        if (count($parts) === 0) {
            $html .= '<span style="color:' . $textColor . ';">' . htmlspecialchars($empty, ENT_QUOTES, 'UTF-8') . '</span>';
        } else {
            foreach ($parts as $part) {
                $part = (string)$part;

                $id = '';
                $name = $part;

                if (preg_match('/#(\d+)/', $part, $matches)) {
                    $id = $matches[1];
                }

                if (preg_match('/^(.*?)\s*\(#\d+\)$/', $part, $matches)) {
                    $name = trim($matches[1]);
                }

                $html .= '<div>';
                $html .= '<span style="color:' . $accentColor . ';">ID ' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '</span>';
                $html .= '<span style="color:' . $textColor . ';"> | ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</span>';
                $html .= '</div>';
            }
        }

        return $html . '</div>';
    }

    private function UpdateStatus(): void
    {
        if (!$this->ReadPropertyBoolean('Enabled')) { $this->SetStatus(104); return; }
        $this->SetStatus(count($this->GetZones()) > 0 ? 102 : 200);
    }

    public function HandleScheduleTimer(bool $state): void
    {
        if (!$state) {
            return;
        }

        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->WriteLog('Zeitsteuerung ignoriert - Zone deaktiviert');
            return;
        }

        if ($this->ReadPropertyInteger('Mode') !== self::MODE_TIME) {
            $this->WriteLog('Zeitsteuerung ignoriert - Betriebsmodus ist nicht Zeitsteuerung');
            return;
        }

        $this->StartArea(false);
    }

    public function HandleScheduleAuto(bool $state): void
    {
        if (!$state) {
            return;
        }

        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->WriteLog('Automatik ignoriert - Zone deaktiviert');
            return;
        }

        if ($this->ReadPropertyInteger('Mode') !== self::MODE_AUTO) {
            $this->WriteLog('Automatik ignoriert - Betriebsmodus ist nicht Automatik');
            return;
        }

        $this->StartArea(false);
    }

    public function GetPlannedDurationSeconds(bool $automatic = false): int
    {
        if (!$this->ReadPropertyBoolean('Enabled')) {
            return 0;
        }

        $zones = $this->GetRunnableZones($automatic);

        if (count($zones) === 0) {
            return 0;
        }

        $durationSeconds = 0;

        foreach ($zones as $zoneID) {
            $minutes = $this->GetDurationMinutesSafe($zoneID);
            if ($minutes > 0) {
                $durationSeconds += $minutes * 60;
            }
        }

        $pauseSeconds = max(0, $this->ReadPropertyInteger('PauseBetweenZonesSeconds'));
        if (count($zones) > 1) {
            $durationSeconds += (count($zones) - 1) * $pauseSeconds;
        }

        if ($this->SelectedValve() !== 0) {
            $durationSeconds += max(0, $this->ReadPropertyInteger('ValveLeadSeconds'));
            $durationSeconds += max(0, $this->ReadPropertyInteger('ValveAfterrunSeconds'));
        }
        return $durationSeconds;
    }

    private function MaintainWeekplan(string $Ident, string $Name): void
    {
        $eventID = @IPS_GetObjectIDByIdent($Ident, $this->InstanceID);

        if ($eventID === false) {
            $eventID = IPS_CreateEvent(2);
            IPS_SetParent($eventID, $this->InstanceID);
            IPS_SetIdent($eventID, $Ident);
            IPS_SetName($eventID, $Name);
            IPS_SetEventActive($eventID, false);
        }

        if (@IPS_GetParent($eventID) !== $this->InstanceID) {
            @IPS_SetParent($eventID, $this->InstanceID);
        }

        // Wichtig: Immer alle 7 Tagesgruppen setzen/reparieren
        for ($day = 0; $day <= 6; $day++) {
            @IPS_SetEventScheduleGroup($eventID, $day, 1 << $day);
        }
        // Wochenplan-Aktion AUS
        @IPS_SetEventScheduleAction($eventID, 0, 'Aus', 0x808080, '');

        // Wochenplan-Aktion EIN
        $automatic = ($Ident === 'ScheduleAuto') ? 'true' : 'false';
        $script = 'IRRA_QueueAreaFromSchedule(' . $this->InstanceID . ', ' . $automatic . ');';
        @IPS_SetEventScheduleAction($eventID, 1, 'Ein', 0x27AE60, $script);

        // Kein allgemeines EventScript verwenden.
        @IPS_SetEventScript($eventID, '');
    }

    public function QueueAreaFromSchedule(bool $automatic): void
    {
        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->WriteLog(($automatic ? 'Automatik' : 'Zeitsteuerung') . ' ignoriert - Zone deaktiviert');
            return;
        }

        if ($automatic && $this->ReadPropertyInteger('Mode') !== self::MODE_AUTO) {
            $this->WriteLog('Automatik ignoriert - Betriebsmodus ist nicht Automatik');
            return;
        }

        if (!$automatic && $this->ReadPropertyInteger('Mode') !== self::MODE_TIME) {
            $this->WriteLog('Zeitsteuerung ignoriert - Betriebsmodus ist nicht Zeitsteuerung');
            return;
        }

        $masterID = @IPS_GetParent($this->InstanceID);
        if ($masterID <= 0 || !@IPS_InstanceExists($masterID) || !function_exists('IRR_QueueArea')) {
            $this->WriteLog('Zone konnte nicht an Master-Queue übergeben werden');
            return;
        }

        @IRR_QueueArea($masterID, $this->InstanceID, $automatic);
    }

    private function UpdateWeekplanVisibility(): void
    {
        $mode = $this->ReadPropertyInteger('Mode');
        $enabled = $this->ReadPropertyBoolean('Enabled');

        $timerID = @$this->GetIDForIdent('ScheduleTimer');
        if ($timerID !== false) {
            IPS_SetHidden($timerID, !$enabled || $mode !== self::MODE_TIME);
        }

        $autoID = @$this->GetIDForIdent('ScheduleAuto');
        if ($autoID !== false) {
            IPS_SetHidden($autoID, !$enabled || $mode !== self::MODE_AUTO);
        }
    }

    private function GetHtmlStyleFromMaster(): array
    {
        $masterID = @IPS_GetParent($this->InstanceID);

        if ($masterID > 0 && @IPS_InstanceExists($masterID) && function_exists('IRR_GetHtmlStyle')) {
            $json = @IRR_GetHtmlStyle($masterID);
            $data = json_decode((string)$json, true);

            if (is_array($data)) {
                return $data;
            }
        }

        return [
            'fontFamily'  => 'Tahoma',
            'fontSize'    => 12,
            'accentColor' => '#4da6ff',
            'textColor'   => '#ffffff'
        ];
    }

    private function RegisterProfiles(): void
    {
        if (!IPS_VariableProfileExists('IRR.Mode')) {
            IPS_CreateVariableProfile('IRR.Mode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('IRR.Mode', self::MODE_MANUAL, 'Manuell', '', -1);
            IPS_SetVariableProfileAssociation('IRR.Mode', self::MODE_TIME, 'Zeitsteuerung', '', -1);
            IPS_SetVariableProfileAssociation('IRR.Mode', self::MODE_AUTO, 'Automatik', '', -1);
        }
        if (!IPS_VariableProfileExists('IRR.SignedSeconds')) {
            IPS_CreateVariableProfile('IRR.SignedSeconds', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('IRR.SignedSeconds', '', ' s');
            IPS_SetVariableProfileValues('IRR.SignedSeconds', -3600, 3600, 1);
        }
        if (!IPS_VariableProfileExists('IRR.Seconds')) {
            IPS_CreateVariableProfile('IRR.Seconds', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText('IRR.Seconds', '', ' s');
            IPS_SetVariableProfileValues('IRR.Seconds', 0, 3600, 1);
        }
    }
}
