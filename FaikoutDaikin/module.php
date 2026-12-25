<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/FaikoutCatalog.php';
require_once __DIR__ . '/../libs/FaikoutVersion.php';
require_once __DIR__ . '/../libs/FaikoutPush.php';

/**
 * Daikin air conditioner via a Faikout (formerly Faikin) ESP32 module, connected over MQTT.
 *
 * Topics of the Faikout firmware (hostname or device ID as <host>):
 *   state/<host>          state of the Faikout itself (false = offline), plus Home Assistant values
 *   state/<host>/status   all air-con values, on change (setting "livestatus") or on request
 *   Faikout/<host>        periodic report every "reporting" seconds, values may be [min, avg, max]
 *                         (older firmware: Faikin/<host>)
 *   setting/<host>        settings, sent back after an empty setting/<host> (some firmware: info/<host>/setting)
 *   error/<host>/<what>   errors, e.g. comms, failed-set, control
 *   command/<host>/…      commands to the Faikout
 *
 * Control (Build 2): command/<host> with a JSON object {"field": value}, typed exactly as the firmware
 * expects (true/false, numbers, one letter for mode and fan). The variable is never set in advance:
 * the Faikout answers with state/<host>/status, a refusal comes as error/<host>/control or failed-set.
 *
 * Own room sensor (Build 6): command/<host>/control {"env": room temperature, "target": desired temperature}
 * every minute and on change. The Faikout then moves the setpoint of the unit itself (Faikout.c: control loop,
 * "tempadjust"); without a new message for "tcontrol" seconds (600) it falls back to the sensor of the unit.
 * If the sensor stays silent longer than RoomSensorTimeout, the module sends the target without "env" once:
 * the Faikout then regulates with the sensor of the unit at once (env = NaN → measured = home) and after
 * tcontrol sets the unit to the desired temperature (controlstop).
 * "Target temperature" then is the desired room temperature, the setpoint of the unit goes to status_unit_temp.
 *
 * Setback (Build 7): switch "setback" lowers the target by SetbackDelta (cooling: raises it). "Target temperature"
 * stays the normal target; the module owns it (like with the room sensor) and the unit setpoint goes to status_unit_temp.
 *
 * Window contacts (Build 6): window open → after the waiting time power off; all closed → power on again,
 * but only if the module switched it off. Per contact the values that mean "open" can be given (e.g. "2" or "false").
 */
class FaikoutDaikin extends IPSModule
{
    use FaikoutPush;

    /** Push messages: name => [switch, default title, default text, placeholders, dialog] (German in locale.json). */
    private const PUSH_MESSAGES = [
        'Unreachable' => ['Not reachable as push message', 'Air conditioner {Name} not reachable', '{Grund} – since {Seit}.',
            'Placeholders: {Name} = name of the instance, {Grund} = what is wrong, {Seit} = time. At most 256 characters.',
            'Push message when not reachable'],
        'Error'       => ['Error of the air conditioner as push message', 'Air conditioner {Name}: error', '{Fehler}',
            'Placeholders: {Name} = name of the instance, {Fehler} = error text as reported by the Faikout. At most 256 characters.',
            'Push message for an error'],
        'Refused'     => ['Rejected change as push message', 'Air conditioner {Name}: change rejected', '{Meldung}',
            'Placeholders: {Name} = name of the instance, {Meldung} = which value was not taken over and why. At most 256 characters.',
            'Push message for a rejected change']
    ];
    private const WEBFRONT = '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}';
    private const PUSHOVER = '{CAA4B646-5571-4B72-8897-7A3739B25C99}'; // module "Pushover" (Store), function TUPO_SendMessage
    private const PUSH_TITLE_MAX = 32;       // longer titles and texts are cut by Symcon (VISU_PostNotification)
    private const PUSH_TEXT_MAX = 256;

    private const MQTT_SERVER  = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    private const MQTT_TX      = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const ARCHIVE      = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const APP_TOPICS   = ['faikout', 'faikin'];
    private const REFRESH_MS   = 60000;  // check every minute
    private const STATUS_AGE   = 55;     // ask for state/<host>/status if older (seconds)
    private const SILENCE_MAX  = 300;    // no message for this long → status 201
    private const STATUS_SILENT = 201;
    private const STATUS_NO_PARENT = 202;
    private const VERIFY_MS    = 5000;   // check pending commands every 5 s
    private const VERIFY_ASK   = 5;      // no status after a command → ask for it (seconds)
    private const VERIFY_MAX   = 20;     // still not reported → not accepted (seconds)
    private const MODE_LETTERS = [1 => 'H', 2 => 'C', 3 => 'A', 4 => 'F', 5 => 'D'];
    private const MODE_TEXTS   = [1 => 'Heat', 2 => 'Cool', 3 => 'Auto', 4 => 'Fan', 5 => 'Dry'];
    /** status_state: what the unit is doing right now (from power, mode and compressor frequency) */
    private const STATE_TEXTS  = [0 => 'Off', 1 => 'Waits', 2 => 'Heats', 3 => 'Cools', 4 => 'Dries', 5 => 'Ventilates'];
    private const FAN_TEXTS    = [-1 => 'Night (quiet)', 0 => 'Auto', 1 => 'Level 1', 2 => 'Level 2', 3 => 'Level 3',
        4 => 'Level 4', 5 => 'Level 5'];
    private const UNITS        = [
        'temp'     => [' °C', 1],
        'kelvin'   => [' K', 1],
        'humidity' => [' %', 0],
        'percent'  => [' %', 0],
        'rpm'      => [' rpm', 0],
        'hertz'    => [' Hz', 0],
        'watt'     => [' W', 0],
        'kwh'      => [' kWh', 2],
        'volt'     => [' V', 2],
        'dbm'      => [' dBm', 0]
    ];
    private const FAN_LETTERS  = [-1 => 'Q', 0 => 'A', 1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'];
    private const ROOM_MIN_GAP = 10;     // send a changed sensor value at most every 10 s
    private const ROOM_MIN     = -20.0;  // plausible room temperatures (°C)
    private const ROOM_MAX     = 50.0;
    private const ROOM_DEFAULT = 21.0;   // desired room temperature if nothing is known yet
    private const WINDOW_GRACE = 30;     // after switching off: "on" in a report within this time is not an override
    private const OPEN_WORDS   = ['open', 'opened', 'tilted', 'offen', 'geöffnet', 'gekippt', 'true', 'on'];

    /** Settings of the Faikout the module keeps (names without dots: "t.max" → "tmax", "ha.enable" → "haenable") */
    private const SETTING_KEYS = ['reporting', 'livestatus', 'fixstatus', 'haenable', 'autoe', 'lockmode',
        'heatover', 'heatback', 'coolover', 'coolback', 'tmin', 'tmax', 'theatmax', 'tcoolmin'];
    /**
     * Defaults from settings.def of the Faikout. The Faikout reports only values that differ from them,
     * so a value missing in a complete settings report has its default.
     */
    private const SETTING_DEFAULTS = ['lockmode' => false, 'heatover' => 6, 'heatback' => 6, 'coolover' => 6,
        'coolback' => 6, 'tmin' => 16, 'tmax' => 32, 'theatmax' => 32, 'tcoolmin' => 16];
    /**
     * All settings of the groups the module writes, with their defaults (settings.def of the Faikout).
     * The Faikout takes a group only as a whole: {"t":{"max":25}} sets every other t.* setting back to its default
     * (Martin, 06.12.2026). So a group is always sent complete – changed values plus the known or default rest.
     */
    private const GROUP_DEFAULTS = [
        't'    => ['min' => 16, 'coolmin' => 16, 'max' => 32, 'heatmax' => 32, 'predicts' => 30, 'predictt' => 120,
            'sample' => 900, 'control' => 600],
        'heat' => ['over' => 6, 'back' => 6],
        'cool' => ['over' => 6, 'back' => 6],
        'ha'   => ['enable' => true, 'switches' => false, 'fanrpm' => false, 'comprpm' => false, '1c' => false,
            'ram' => false, 'domain' => 'local']
    ];
    /** Control values in the form: field => [setting key, group, name in the group, minimum, maximum] (whole °C) */
    private const CONTROL_FIELDS = [
        'DevHeatOver' => ['heatover', 'heat', 'over', 0, 20],
        'DevHeatBack' => ['heatback', 'heat', 'back', 0, 20],
        'DevCoolOver' => ['coolover', 'cool', 'over', 0, 20],
        'DevCoolBack' => ['coolback', 'cool', 'back', 0, 20],
        'DevTMin'     => ['tmin', 't', 'min', 10, 35],
        'DevTMax'     => ['tmax', 't', 'max', 10, 35],
        'DevTHeatMax' => ['theatmax', 't', 'heatmax', 10, 35],
        'DevTCoolMin' => ['tcoolmin', 't', 'coolmin', 10, 35]
    ];

    /** Selection read once per call (the property does not change during a call) */
    private ?array $selection = null;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(self::MQTT_SERVER);

        $this->RegisterPropertyString('Hostname', '');
        $this->RegisterPropertyString('ValueSelection', '[]');
        $this->RegisterPropertyBoolean('AllowControl', false);
        $this->RegisterPropertyInteger('RoomSensor', 0);
        $this->RegisterPropertyInteger('RoomSensorTimeout', 150); // Shelly H&T Gen3 & co. report only every 2 h when nothing changes
        $this->RegisterPropertyFloat('SetbackDelta', 0);            // 0 = no setback
        $this->RegisterPropertyString('WindowContacts', '[]');      // yes/no contacts: VariableID, Inverted
        $this->RegisterPropertyString('WindowValueContacts', '[]'); // contacts with several states: VariableID, OpenValues
        $this->RegisterPropertyInteger('WindowDelay', 60);
        $this->RegisterPropertyBoolean('NotifyOffline', false);     // message in the Symcon message window when not reachable
        $this->RegisterPropertyInteger('PushTarget1', 0);           // targets of push messages (tile visualization, WebFront, Pushover)
        $this->RegisterPropertyInteger('PushTarget2', 0);
        $this->RegisterPushProperties();
        $this->RegisterPropertyInteger('WindowAction', 0);          // 0 = switch off, 1 = only turn down, 2 = fan only, 3 = cooling: fan only, heating: turn down

        // Same name as in Kris' module, so a known device ID is kept on update
        $this->RegisterAttributeString('state_id', '');
        $this->RegisterAttributeString('SeenValues', '[]');
        $this->RegisterAttributeString('DeviceSettings', '{}');
        $this->RegisterAttributeInteger('LastMessage', 0);
        $this->RegisterAttributeInteger('LastStatus', 0);
        // Taken over from "Faikin 4 Daikin": control stays allowed (see DetectLegacyControl)
        $this->RegisterAttributeBoolean('LegacyChecked', false);
        $this->RegisterAttributeBoolean('LegacyControl', false);
        $this->RegisterAttributeString('Pending', '{}');
        $this->RegisterAttributeString('LastControl', '');
        // Same name as in Kris' module: option "night mode when switching on" is kept on update
        $this->RegisterAttributeBoolean('silentModeOnStart', false);
        // Own room sensor: desired room temperature and the last transmission (for the form)
        $this->RegisterAttributeFloat('RoomTarget', 0);
        $this->RegisterAttributeString('RoomInfo', '');
        $this->RegisterAttributeBoolean('RoomFallback', false);
        $this->RegisterAttributeBoolean('LockModeSet', false);
        $this->RegisterAttributeBoolean('SetbackOn', false);
        $this->RegisterAttributeFloat('LastUnitCommand', 0);   // setpoint last sent to the unit without room sensor
        // Window contacts: switched off by the module / switched on by hand while open
        $this->RegisterAttributeBoolean('WindowPaused', false);
        $this->RegisterAttributeInteger('WindowPausedAt', 0);
        $this->RegisterAttributeBoolean('WindowOverride', false);
        $this->RegisterAttributeBoolean('WindowLowered', false);     // turned down (not off) for an open window
        $this->RegisterAttributeString('NotifiedProblem', '');      // problem a message was written for ('' = none)
        $this->RegisterAttributeInteger('WindowFanMode', 0);         // switched to fan only for an open window: mode before (0 = not)

        $this->RegisterTimer('Refresh', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Refresh\', \'\');');
        $this->RegisterTimer('Verify', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Verify\', \'\');');
        $this->RegisterTimer('Window', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Window\', \'\');');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->selection = null;
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        if (!$this->ReadAttributeBoolean('LegacyChecked')) {
            $this->DetectLegacyControl(); // before MaintainValues, which sets or removes the actions
        }
        $host = $this->Hostname();
        $this->SetReceiveDataFilter($this->ReceiveFilter($host, $this->DeviceID()));
        $this->RegisterLinkedVariables();
        if ($this->ReadAttributeBoolean('SetbackOn') && !$this->SetbackConfigured()) {
            $this->EndSetbackWithoutFunction();
        }
        if ($this->ReadAttributeBoolean('WindowLowered') && !$this->WindowLowerConfigured()) {
            $this->WriteAttributeBoolean('WindowLowered', false);
            $this->RestoreUnitTarget();
        }
        if ($this->ReadAttributeInteger('WindowFanMode') > 0 && !$this->WindowFanConfigured()) {
            $this->EndWindowFan($this->Translate('Window contact changed – back to %s.'));
        }
        if (!$this->RoomSensorActive()) {
            $this->WriteAttributeString('RoomInfo', '');
            $this->WriteAttributeBoolean('RoomFallback', false);
            $this->WriteAttributeBoolean('LockModeSet', false);
        }
        if (!$this->ModuleOwnsTarget()) {
            // Next time the target starts again from the setpoint of the unit
            $this->WriteAttributeFloat('RoomTarget', 0);
        }
        $this->MaintainValues();

        if ($host === '') {
            $this->SetTimerInterval('Refresh', 0);
            $this->SetTimerInterval('Window', 0);
            $this->SetStatusIfChanged(104);
            return;
        }
        $this->SetTimerInterval('Refresh', self::REFRESH_MS);
        $this->SetStatusIfChanged($this->HasActiveParent() ? 102 : self::STATUS_NO_PARENT);
        $this->RequestStatus();
        $this->SendRoomControl(true);
        $this->EvaluateWindows();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message !== VM_UPDATE) {
            return;
        }
        if ($SenderID === $this->ReadPropertyInteger('RoomSensor')) {
            if (!empty($Data[1])) { // only a changed value; unchanged ones are sent with the minute
                $this->SendRoomControl();
            }
            return;
        }
        if (in_array($SenderID, array_column($this->WindowContacts(), 'id'), true)) {
            $this->EvaluateWindows();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if ($this->HandlePushAction((string) $Ident, is_scalar($Value) ? (string) $Value : '')) {
            return;
        }
        switch ($Ident) {
            case 'TargetTest':
                $this->TargetTest((string) $Value);
                return;
            case 'TargetKind':
                $field = json_decode((string) $Value, true);
                if (is_array($field) && in_array($field[0] ?? '', ['PushTarget1Kind', 'PushTarget2Kind'], true)) {
                    $this->UpdateFormField((string) $field[0], 'caption', $this->TargetKindText((int) ($field[1] ?? 0)));
                }
                return;
            case 'Refresh':
                $this->Refresh();
                return;
            case 'RequestStatus':
                $this->RequestStatus();
                return;
            case 'SelectAll':
                $this->SelectAllValues((bool) $Value);
                return;
            case 'Verify':
                $this->VerifyPending();
                return;
            case 'Window':
                $this->WindowTimer();
                return;
            case 'RevokeLegacy':
                $this->RevokeLegacyControl();
                return;
            case 'SendSettings':
                $this->SendDeviceSettings((string) $Value);
                return;
            case 'SendControlSettings':
                $this->SendControlSettings((string) $Value);
                return;
            case 'manual_restart': // ident of Kris' module
                $this->RestartDevice();
                return;
            case 'reload_setting': // ident of Kris' module
                $this->ReloadSettings();
                return;
        }
        if ($Ident === 'status_temp' && $this->ModuleOwnsTarget()) {
            $this->SetRoomTarget($Value);
            return;
        }
        if (isset(FaikoutCatalog::CONTROLS[$Ident])) {
            $this->Control($Ident, $Value);
            return;
        }
        if (isset(FaikoutCatalog::SETTING_CONTROLS[$Ident])) {
            $this->ControlSetting($Ident, (bool) $Value);
            return;
        }
        if ($Ident === 'setback') {
            $this->SetSetback((bool) $Value);
            return;
        }
        if (in_array($Ident, FaikoutCatalog::LOCAL_CONTROLS, true)) {
            $this->SetSilentModeOnStart((bool) $Value);
            return;
        }
        throw new Exception('Invalid ident: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'] = $this->FillForm($form['elements']);
        $form['actions'] = $this->FillForm($form['actions']);
        return json_encode(FaikoutVersion::Append($form));
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Topic'])) {
            return '';
        }
        $topic = (string) $data['Topic'];
        $raw = (string) ($data['Payload'] ?? '');
        $parts = explode('/', $topic);
        if (count($parts) < 2 || !$this->IsOwnTarget($parts[1])) {
            return '';
        }
        $this->SendDebug('MQTT ' . $topic, $raw, 0);

        $prefix = strtolower($parts[0]);
        $suffix = implode('/', array_slice($parts, 2));
        $raw = self::Text($raw);
        $payload = $this->DecodePayload($raw);

        if ($prefix === 'command') {
            return ''; // our own commands, mirrored by the broker
        }
        $this->WriteAttributeInteger('LastMessage', time());
        if ($this->GetStatus() === self::STATUS_SILENT) {
            $this->SetStatus(102);
        }

        if ($prefix === 'state' && $suffix === '') {
            $this->HandleDeviceState($payload);
        } elseif ($prefix === 'state' && $suffix === 'status') {
            $this->WriteAttributeInteger('LastStatus', time());
            $this->HandleValues($payload, false);
        } elseif (in_array($prefix, self::APP_TOPICS, true) && $suffix === '') {
            $this->HandleValues($payload, true);
        } elseif (($prefix === 'setting' && $suffix === '') || ($prefix === 'info' && in_array(strtolower($suffix), ['setting', 'settings'], true))) {
            $this->HandleSettings($payload);
        } elseif ($prefix === 'error') {
            $this->HandleError($suffix, $payload, $raw);
        }
        $this->NotifyReachability();
        return '';
    }

    /** Asks the Faikout for a complete status report and its settings. */
    public function RequestStatus(): bool
    {
        $host = $this->Hostname();
        if ($host === '' || !$this->HasActiveParent()) {
            return false;
        }
        $this->Publish('command/' . $host . '/status', '');
        $this->Publish('setting/' . $host, '');
        return true;
    }

    /** Ticks or unticks every value in the value selection (takes effect after "Apply changes"). */
    public function SelectAllValues(bool $show): void
    {
        $rows = $this->SelectionRows();
        foreach ($rows as &$row) {
            $row['Show'] = $show;
        }
        unset($row);
        $this->UpdateFormField('ValueSelection', 'values', json_encode($rows));
    }

    // Functions of Kris' module "Faikin 4 Daikin" (FAIKIN_…), kept so existing scripts keep working

    /** Sets the Faikout setting "dark": true = LED of the Faikout off (meaning as in Kris' module). */
    public function SetFaikinLed(bool $state): void
    {
        $this->ControlSetting('setting_dark', $state);
    }

    /** Option: switching on also sets the fan to night (quiet). */
    public function SetSilentModeOnStart(bool $state): void
    {
        $this->WriteAttributeBoolean('silentModeOnStart', $state);
        if (@$this->GetIDForIdent('silentModeOnStart') !== false) {
            $this->SetValue('silentModeOnStart', $state);
        }
    }

    /** Restarts the Faikout (not the air conditioner). */
    public function RestartDevice(): void
    {
        $this->RequireControl();
        $this->Publish('command/' . $this->Hostname() . '/restart', '');
        $this->ShowControlResult($this->Translate('Restart of the Faikout requested.'));
    }

    /** Asks the Faikout for its settings. */
    public function ReloadSettings(): void
    {
        if ($this->Hostname() !== '' && $this->HasActiveParent()) {
            $this->Publish('setting/' . $this->Hostname(), '');
        }
    }

    // ------------------------------------------------------------ receiving

    /**
     * "Operating state" in plain words: Off, Waiting (on, compressor or own fan stopped), Heating, Cooling, Drying, Fan only.
     * Only for units that report the compressor frequency – without it "on" does not tell whether it is working.
     */
    private function UpdateOperatingState(array $payload): void
    {
        // "comp" is the compressor of the outdoor unit: with a multi-split it also runs for the other indoor
        // units. So this unit only counts as working while its own fan turns ("fanrpm", if reported) – muckel, 25.12.2026
        foreach (['comp' => 'Comp', 'fanrpm' => 'FanRpm'] as $field => $buffer) {
            if (array_key_exists($field, $payload)) {
                $value = is_array($payload[$field]) ? ($payload[$field][1] ?? null) : $payload[$field];
                if (is_numeric($value)) {
                    $this->SetBuffer($buffer, (string) (float) $value);
                }
            }
        }
        $comp = $this->GetBuffer('Comp');
        $fan = $this->GetBuffer('FanRpm');
        $power = @$this->GetIDForIdent('status_power');
        $mode = $this->CurrentMode();
        if ($comp === '' || $power === false || $mode === null) {
            return;
        }
        $modes = FaikoutCatalog::MODES;
        if (GetValue($power) !== true) {
            $state = 0;
        } elseif ($mode === $modes['F']) {
            $state = 5;
        } elseif ((float) $comp <= 0 || ($fan !== '' && (float) $fan <= 0)) {
            $state = 1;
        } elseif ($mode === $modes['D']) {
            $state = 4;
        } elseif ($mode === $modes['A']) {
            $heat = @$this->GetIDForIdent('status_heat'); // in auto mode the unit says which way it works
            $state = $heat !== false && GetValue($heat) === false ? 3 : 2;
        } else {
            $state = $mode === $modes['C'] ? 3 : 2;
        }
        $this->StoreValue('status_state', $state);
    }

    /** state/<host>: false = Faikout offline (last will), otherwise its own state. */
    private function HandleDeviceState($payload): void
    {
        if ($payload === false || $payload === 'false') {
            $this->StoreValue('state_up', false);
            return;
        }
        if (!is_array($payload)) {
            return;
        }
        $this->StoreValue('state_up', true);
        $id = $payload['id'] ?? '';
        if (is_string($id) && preg_match('/^[0-9A-Fa-f]{12}$/', $id) && $id !== $this->DeviceID()) {
            $this->WriteAttributeString('state_id', strtoupper($id));
            $this->SetReceiveDataFilter($this->ReceiveFilter($this->Hostname(), strtoupper($id)));
            $this->SendDebug('Device', 'Geräte-ID ' . $id . ' übernommen', 0);
        }
        foreach (FaikoutCatalog::DEVICE_FIELDS as $field => $ident) {
            if (array_key_exists($field, $payload)) {
                $this->StoreValue($ident, $payload[$field]);
            }
        }
        if (isset($payload['version']) && is_scalar($payload['version'])) {
            // "5298aa2d" alone says little – with the build date one sees how old the firmware is
            $version = (string) $payload['version'];
            $built = isset($payload['build']) ? strtotime((string) $payload['build']) : false;
            $this->StoreValue('state_version', $built ? $version . ' (' . date('d.m.Y', $built) . ')' : $version);
        }
    }

    /**
     * state/<host>/status or the periodic report.
     * In the report, a value that changed during the period comes as [min, avg, max] (numbers)
     * or as a share 0…1 (booleans). Then the average is used, a boolean share is skipped
     * (the current state is unknown, state/<host>/status brings it).
     */
    private function HandleValues($payload, bool $report): void
    {
        if (!is_array($payload)) {
            return;
        }
        $owned = $this->ModuleOwnsTarget();
        $modeBefore = $this->CurrentMode();
        foreach (FaikoutCatalog::STATUS_FIELDS as $field => $ident) {
            if (!array_key_exists($field, $payload)) {
                continue;
            }
            if ($ident === 'status_temp' && $owned) {
                // The setpoint of the unit is moved (room sensor, setback); "Target temperature" stays the normal target
                $this->StoreValue('status_unit_temp', $payload[$field], $report);
                continue;
            }
            $this->StoreValue($ident, $payload[$field], $report);
        }
        if ($owned) {
            $this->FollowRoomTarget($payload);
            if (($this->SetbackActive() || $this->ReadAttributeBoolean('WindowLowered')) && $modeBefore !== null && $this->CurrentMode() !== $modeBefore) {
                $this->ApplyTarget(); // heating ↔ cooling: setback / turning down go the other way
            }
        }
        $this->UpdateOperatingState($payload);
        if ($this->ReadAttributeInteger('WindowFanMode') > 0 && $modeBefore === FaikoutCatalog::MODES['F']
            && $this->CurrentMode() !== FaikoutCatalog::MODES['F']) {
            $this->WindowFanChangedByHand();
        }
        if (array_key_exists('power', $payload) && $this->ToBool($payload['power'], $report) === true) {
            $this->PowerOnReported();
        }
        if (isset($payload['ble']) && is_array($payload['ble'])) {
            foreach (FaikoutCatalog::BLE_FIELDS as $field => $ident) {
                if (array_key_exists($field, $payload['ble'])) {
                    $this->StoreValue($ident, $payload['ble'][$field], $report);
                }
            }
        }
        if ($this->PendingList() !== []) {
            $this->VerifyPending();
        }
    }

    /**
     * Settings of the Faikout (answer to an empty setting/<host>). The Faikout sends them nested
     * ({"t":{"max":25},"heat":{"over":1}}) and only values that differ from its defaults. A complete report
     * (recognisable by the WLAN/MQTT settings every connected Faikout has) therefore also tells us the defaults;
     * any other settings message only changes the values it contains.
     */
    private function HandleSettings($payload): void
    {
        if (!is_array($payload) || $payload === []) {
            return;
        }
        $flat = self::FlattenSettings($payload);
        $known = $this->KnownSettings();
        $rangeBefore = $this->TempRange();
        $groups = $known['groups'] ?? [];
        if (self::IsCompleteSettings($flat)) {
            $known = array_merge($known, self::SETTING_DEFAULTS, ['read' => time()]);
            $groups = []; // a complete report lists every value that is not the default
        }
        foreach ($flat as $name => $value) {
            if (preg_match('/^(' . implode('|', array_keys(self::GROUP_DEFAULTS)) . ')\.(.+)$/', (string) $name, $m)
                && array_key_exists($m[2], self::GROUP_DEFAULTS[$m[1]]) && !is_array($value)) {
                $groups[$m[1] . '.' . $m[2]] = $value;
            }
        }
        if ($groups !== []) {
            $known['groups'] = $groups; // values of the groups that differ from the default
        } else {
            unset($known['groups']);
        }
        foreach ($flat as $name => $value) {
            $key = str_replace('.', '', strtolower($name));
            if ($key === 'ha') {
                $key = 'haenable'; // older name of ha.enable
            }
            if (in_array($key, self::SETTING_KEYS, true) && !is_array($value)) {
                $known[$key] = $value;
            }
        }
        $this->WriteAttributeString('DeviceSettings', json_encode($known));
        if ($this->TempRange() !== $rangeBefore) {
            foreach (['status_temp', 'status_autot'] as $ident) {
                if (@$this->GetIDForIdent($ident) !== false) {
                    $this->RegisterValue($ident); // slider follows t.min/t.max of the Faikout
                }
            }
        }
        $this->UpdateSettingFields();
        foreach (FaikoutCatalog::SETTING_CONTROLS as $ident => $field) {
            if (array_key_exists($field, $flat)) {
                $this->StoreValue($ident, $flat[$field]);
            }
        }
        if ($this->PendingList() !== []) {
            $this->VerifyPending();
        }
    }

    /** {"t":{"max":25}} → ["t.max" => 25]; lists (e.g. "blink":[…]) stay values */
    private static function FlattenSettings(array $settings, string $prefix = ''): array
    {
        $flat = [];
        foreach ($settings as $name => $value) {
            $name = $prefix . $name;
            if (is_array($value) && $value !== [] && array_keys($value) !== range(0, count($value) - 1)) {
                $flat += self::FlattenSettings($value, $name . '.');
            } else {
                $flat[$name] = $value;
            }
        }
        return $flat;
    }

    /** A complete settings report contains the WLAN and MQTT settings – the module never sends those. */
    private static function IsCompleteSettings(array $flat): bool
    {
        foreach (array_keys($flat) as $name) {
            if (preg_match('/^(wifi|mqtt)\./i', (string) $name)) {
                return true;
            }
        }
        return false;
    }

    private function KnownSettings(): array
    {
        $known = json_decode($this->ReadAttributeString('DeviceSettings'), true);
        return is_array($known) ? $known : [];
    }

    private function HandleError(string $what, $payload, string $raw): void
    {
        $refused = is_array($payload) && $this->RefusedByDevice($what, $payload);
        if ($what === 'failed-set') {
            $this->StoreValue('error_failed_set', $this->ShortText($payload, $raw));
            return;
        }
        $text = $raw;
        if (is_array($payload)) {
            $text = (string) ($payload['description'] ?? $payload['error'] ?? json_encode($payload));
            if (isset($payload['field'])) {
                $text = $payload['field'] . ': ' . $text;
            }
        }
        $text = ($what !== '' ? $what . ': ' : '') . $text;
        $this->StoreValue('error_description', $text);
        if ($refused) {
            return; // already reported as a rejected change
        }
        $this->PushIfEnabled('Error', ['{Name}' => IPS_GetName($this->InstanceID), '{Fehler}' => $text]);
    }

    // ------------------------------------------------------------ values

    /** Converts a received value to the variable type and writes it, if the value is selected. */
    private function StoreValue(string $ident, $raw, bool $report = false): void
    {
        $value = $this->ConvertValue($ident, $raw, $report);
        if ($value === null) {
            return;
        }
        $this->MarkSeen($ident);
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            if (!$this->IsShown($ident)) {
                return;
            }
            $this->RegisterValue($ident);
            $id = $this->GetIDForIdent($ident);
        }
        if (IPS_GetVariable($id)['VariableUpdated'] === 0 || $this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    /** Returns null if the value cannot be used. */
    private function ConvertValue(string $ident, $raw, bool $report)
    {
        [, , $type, $kind] = FaikoutCatalog::VALUES[$ident];
        if (is_array($raw)) {
            // [min, avg, max] of the periodic report
            if (count($raw) !== 3 || !is_numeric($raw[1])) {
                return null;
            }
            $raw = $raw[1];
        }
        if ($raw === null) {
            return null;
        }
        switch ($kind) {
            case 'mode':
                return FaikoutCatalog::MODES[strtoupper((string) $raw)] ?? null;
            case 'fan':
                return FaikoutCatalog::FANS[strtoupper((string) $raw)] ?? null;
            case 'kwh':
                return is_numeric($raw) ? round((float) $raw / 1000, 3) : null;
        }
        if (in_array($ident, ['status_autoon', 'status_autooff'], true)) {
            $time = (string) $raw;
            return preg_match('/^\d{1,2}:\d{2}$/', $time) ? ($time === '00:00' ? '–' : $time) : null;
        }
        switch ($type) {
            case VARIABLETYPE_BOOLEAN:
                return $this->ToBool($raw, $report);
            case VARIABLETYPE_INTEGER:
                return is_numeric($raw) ? (int) round((float) $raw) : null;
            case VARIABLETYPE_FLOAT:
                return is_numeric($raw) ? round((float) $raw, 2) : null;
            default:
                return is_scalar($raw) ? (string) $raw : null;
        }
    }

    private function ToBool($raw, bool $report): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_numeric($raw)) {
            $share = (float) $raw;
            if ($report && $share > 0 && $share < 1) {
                return null; // changed during the report period
            }
            return $share >= 0.5;
        }
        $text = strtolower(trim((string) $raw));
        if (in_array($text, ['true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($text, ['false', 'off', 'no'], true)) {
            return false;
        }
        return null;
    }

    /** Creates, updates or removes the variables according to the selection. */
    private function MaintainValues(): void
    {
        foreach (FaikoutCatalog::VALUES as $ident => $def) {
            $exists = @$this->GetIDForIdent($ident) !== false;
            // Values of a module function go away with the function; other values stay once they exist
            $present = in_array($ident, FaikoutCatalog::FEATURE_VALUES, true) ? $this->IsSeen($ident) : ($exists || $this->IsSeen($ident));
            if ($this->IsShown($ident) && $present) {
                $this->RegisterValue($ident);
            } elseif ($exists && !$this->IsArchived($ident)) {
                $this->UnregisterVariable($ident);
            }
        }
        if (@$this->GetIDForIdent('setback') !== false && $this->GetValue('setback') !== $this->ReadAttributeBoolean('SetbackOn')) {
            $this->SetValue('setback', $this->ReadAttributeBoolean('SetbackOn'));
        }
        if (@$this->GetIDForIdent('silentModeOnStart') !== false) {
            $option = $this->ReadAttributeBoolean('silentModeOnStart');
            if ($this->GetValue('silentModeOnStart') !== $option) {
                $this->SetValue('silentModeOnStart', $option);
            }
        }
        foreach (FaikoutCatalog::LEGACY as $ident) {
            if (@$this->GetIDForIdent($ident) !== false && !$this->IsArchived($ident)) {
                $this->UnregisterVariable($ident);
            }
        }
        if ($this->RoomSensorActive() && @$this->GetIDForIdent('status_temp') !== false) {
            $this->StoreValue('status_temp', $this->RoomTarget());
        }
    }

    private function RegisterValue(string $ident): void
    {
        [, $name, $type, $kind, $position] = FaikoutCatalog::VALUES[$ident];
        $controllable = $this->IsControllable($ident);
        $presentation = $this->Presentation($kind, $controllable ? $ident : null);
        $this->MaintainVariable($ident, $this->Translate($name), $type, $presentation, $position, true);
        if ($controllable) {
            $this->EnableAction($ident);
        } else {
            $this->DisableAction($ident);
        }
    }

    /** Display of a value; with $controlIdent the display for a variable with action. */
    private function Presentation(string $kind, ?string $controlIdent = null): array
    {
        if ($controlIdent !== null) {
            switch ($kind) {
                case 'onoff':
                    return ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH];
                case 'mode':
                    return $this->Enumeration(self::MODE_TEXTS);
                case 'fan':
                    return $this->Enumeration(self::FAN_TEXTS);
            }
            [, , $min, $max, $step] = FaikoutCatalog::CONTROLS[$controlIdent];
            if ($kind === 'temp') {
                [$min, $max] = $this->TempRange();
            }
            [$suffix, $digits] = self::UNITS[$kind] ?? ['', 0];
            return [
                'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
                'MIN'          => $min,
                'MAX'          => $max,
                'STEP_SIZE'    => $step,
                'DIGITS'       => $digits,
                'SUFFIX'       => $suffix,
                'USAGE_TYPE'   => $kind === 'temp' ? 0 : 5 // 0 = temperature, 5 = none
            ];
        }
        switch ($kind) {
            case 'onoff':
                return $this->BoolPresentation('Off', 'On');
            case 'yesno':
                return $this->BoolPresentation('No', 'Yes');
            case 'mode':
                return $this->TextIntervals(self::MODE_TEXTS);
            case 'fan':
                return $this->TextIntervals(self::FAN_TEXTS);
            case 'state':
                return $this->TextIntervals(self::STATE_TEXTS);
            case 'text':
                return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION];
        }
        [$suffix, $digits] = self::UNITS[$kind] ?? ['', 0];
        return [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'SUFFIX'       => $suffix,
            'DIGITS'       => $digits
        ];
    }

    /** Integer with action: one option per value (an enumeration option only knows these five keys). */
    private function Enumeration(array $texts): array
    {
        $options = [];
        foreach ($texts as $value => $text) {
            $options[] = ['Value' => $value, 'Caption' => $this->Translate($text), 'IconActive' => false, 'IconValue' => '', 'Color' => -1];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode($options)];
    }

    private function BoolPresentation(string $false, string $true): array
    {
        $options = [];
        foreach ([false => $false, true => $true] as $value => $caption) {
            $options[] = [
                'Value' => (bool) $value, 'Caption' => $this->Translate($caption),
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1,
                'ContentColorActive' => false, 'ContentColorValue' => -1
            ];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'OPTIONS' => json_encode($options)];
    }

    /** Integer without action: one interval per value with a fixed text (shown as text, not as number). */
    private function TextIntervals(array $texts): array
    {
        $intervals = [];
        foreach ($texts as $value => $text) {
            $intervals[] = [
                'IntervalMinValue' => $value, 'IntervalMaxValue' => $value,
                'ConstantActive' => true, 'ConstantValue' => $this->Translate($text),
                'ConversionFactor' => 1,
                'PrefixActive' => false, 'PrefixValue' => '', 'SuffixActive' => false, 'SuffixValue' => '',
                'DigitsActive' => false, 'DigitsValue' => 0,
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1,
                'ContentColorActive' => false, 'ContentColorValue' => -1
            ];
        }
        return [
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'INTERVALS_ACTIVE' => true,
            'INTERVALS'        => json_encode($intervals)
        ];
    }

    // ------------------------------------------------------------ control

    private function ControlAllowed(): bool
    {
        return $this->ReadPropertyBoolean('AllowControl') || $this->ReadAttributeBoolean('LegacyControl');
    }

    private function IsControllable(string $ident): bool
    {
        return $this->IsControlIdent($ident) && $this->ControlAllowed();
    }

    private function IsControlIdent(string $ident): bool
    {
        return isset(FaikoutCatalog::CONTROLS[$ident]) || isset(FaikoutCatalog::SETTING_CONTROLS[$ident])
            || in_array($ident, FaikoutCatalog::LOCAL_CONTROLS, true);
    }

    /** Throws a clear message if control is not allowed or the Faikout cannot be reached. */
    private function RequireControl(): void
    {
        if (!$this->ControlAllowed()) {
            throw new Exception($this->Translate('Control is not allowed. Tick "Allow control" in the instance.'));
        }
        if ($this->Hostname() === '' || !$this->HasActiveParent()) {
            throw new Exception($this->Translate('The Faikout cannot be reached: hostname missing or MQTT server not active.'));
        }
    }

    /** Sends a setting of the Faikout itself (setting/<host>) and asks for the settings to confirm it. */
    private function ControlSetting(string $ident, bool $value): void
    {
        $this->RequireControl();
        $field = FaikoutCatalog::SETTING_CONTROLS[$ident];
        $this->Publish('setting/' . $this->Hostname(), json_encode([$field => $value]));
        $this->Publish('setting/' . $this->Hostname(), '');
        $this->AddPending($ident, $value);
        $this->ShowControlResult(sprintf($this->Translate('Sent: %s → %s'), $this->ValueName($ident), $this->FormatValue($ident, $value)));
    }

    /** Button "Send to Faikout" in the form: reporting interval, live status, Home Assistant. */
    private function SendDeviceSettings(string $json): void
    {
        $input = json_decode($json, true);
        if (!is_array($input) || $this->Hostname() === '' || !$this->HasActiveParent()) {
            return;
        }
        $settings = [
            'reporting'  => max(0, min(3600, (int) ($input['reporting'] ?? 60))),
            'livestatus' => (bool) ($input['livestatus'] ?? false)
        ];
        // lockmode only when known or ticked – an unknown setting shown as "off" must not switch it off
        $known = $this->KnownSettings();
        if (array_key_exists('lockmode', $input) && (!empty($input['lockmode']) || array_key_exists('lockmode', $known))) {
            $settings['lockmode'] = (bool) $input['lockmode'];
        }
        // "ha.enable" belongs to the group "ha", which can only be sent complete – so only once it has been read
        if (isset($known['read']) && array_key_exists('haenable', $input)) {
            $settings += $this->CompleteGroups(['ha.enable' => (bool) $input['haenable']]);
        }
        $this->Publish('setting/' . $this->Hostname(), json_encode($settings));
        $this->Publish('setting/' . $this->Hostname(), '');
        $this->ShowControlResult($this->Translate('Settings sent to the Faikout.'));
    }

    /**
     * Button "Send control values": heat.over/back, cool.over/back, t.min/max/heatmax/coolmin.
     * Only after the settings have been read (otherwise the form shows defaults, not the values of the Faikout),
     * and only if a value differs from the known one – its group goes complete, see GROUP_DEFAULTS.
     */
    private function SendControlSettings(string $json): void
    {
        $input = json_decode($json, true);
        if (!is_array($input) || $this->Hostname() === '' || !$this->HasActiveParent()) {
            return;
        }
        $known = $this->KnownSettings();
        if (!isset($known['read'])) {
            $this->ShowControlResult($this->Translate('Read the settings of the Faikout first ("Reload settings").'));
            return;
        }
        $values = [];
        foreach (self::CONTROL_FIELDS as [$key, , , $min, $max]) {
            $values[$key] = is_numeric($input[$key] ?? null) ? max($min, min($max, (int) round((float) $input[$key]))) : (int) $known[$key];
        }
        if ($values['tmin'] >= $values['tmax']) {
            $this->ShowControlResult($this->Translate('Not sent: the lowest target must be below the highest target.'));
            return;
        }
        $changed = [];
        foreach (self::CONTROL_FIELDS as [$key, $group, $name]) {
            if (!isset($known[$key]) || (int) round((float) $known[$key]) !== $values[$key]) {
                $changed[$group . '.' . $name] = $values[$key];
            }
        }
        if ($changed === []) {
            $this->ShowControlResult($this->Translate('No value changed – nothing sent.'));
            return;
        }
        $this->Publish('setting/' . $this->Hostname(), json_encode($this->CompleteGroups($changed)));
        $this->Publish('setting/' . $this->Hostname(), '');
        $changed = array_map(static fn (string $setting, int $value): string => $setting . ' ' . $value, array_keys($changed), $changed);
        $this->ShowControlResult(sprintf($this->Translate('Control values sent to the Faikout: %s'), implode(', ', $changed)));
    }

    /**
     * ["t.max" => 25] → ["t" => [every t.* setting: 25 for max, the rest as known from the Faikout or its default]].
     * Only groups with a changed value are included.
     */
    private function CompleteGroups(array $changes): array
    {
        $known = $this->KnownSettings()['groups'] ?? [];
        $settings = [];
        foreach ($changes as $setting => $value) {
            [$group] = explode('.', $setting, 2);
            if (isset($settings[$group])) {
                continue;
            }
            foreach (self::GROUP_DEFAULTS[$group] as $name => $default) {
                $full = $group . '.' . $name;
                $current = $changes[$full] ?? $known[$full] ?? $default;
                $settings[$group][$name] = is_bool($default) ? (bool) $current : (is_int($default) ? (int) round((float) $current) : (string) $current);
            }
        }
        return $settings;
    }

    /** Values and switches of the panel "Settings of the Faikout" after new settings arrived */
    private function UpdateSettingFields(): void
    {
        $this->UpdateFormField('DeviceInfo', 'caption', $this->DeviceInfoText());
        foreach ($this->SettingFieldValues() as $field => $value) {
            $this->UpdateFormField($field, 'value', $value);
        }
        $read = isset($this->KnownSettings()['read']);
        foreach (array_keys(self::CONTROL_FIELDS) as $field) {
            $this->UpdateFormField($field, 'enabled', $read);
        }
        $this->UpdateFormField('SendControl', 'enabled', $read);
        $this->UpdateFormField('DevHA', 'enabled', $read);
        $this->UpdateFormField('ControlInfo', 'caption', $this->ControlInfoText());
    }

    /** Known values for the fields of the panel "Settings of the Faikout" (fields without a known value are left out) */
    private function SettingFieldValues(): array
    {
        $known = $this->KnownSettings();
        $values = [];
        foreach (['DevReporting' => 'reporting', 'DevLivestatus' => 'livestatus', 'DevHA' => 'haenable', 'DevLockmode' => 'lockmode'] as $field => $key) {
            if (array_key_exists($key, $known)) {
                $values[$field] = $field === 'DevReporting' ? (int) $known[$key] : (bool) $known[$key];
            }
        }
        foreach (self::CONTROL_FIELDS as $field => [$key]) {
            $values[$field] = (int) round((float) ($known[$key] ?? self::SETTING_DEFAULTS[$key]));
        }
        return $values;
    }

    private function ControlInfoText(): string
    {
        $read = $this->KnownSettings()['read'] ?? 0;
        if (!$read) {
            return $this->Translate('Not read from the Faikout yet – press "Reload settings" first.');
        }
        return sprintf($this->Translate('Read from the Faikout: %s'), date('d.m.Y H:i', (int) $read));
    }

    /**
     * Instances of "Faikin 4 Daikin" (same module ID after the Store takeover) could always switch.
     * They are recognised once by a value variable with an action – this module never sets one
     * without "Allow control". Then control stays allowed, so schedules and scripts keep working.
     */
    private function DetectLegacyControl(): void
    {
        foreach (array_keys(FaikoutCatalog::VALUES) as $ident) {
            if (!$this->IsControlIdent($ident)) {
                continue;
            }
            $id = @$this->GetIDForIdent($ident);
            if ($id !== false && IPS_GetVariable($id)['VariableAction'] === $this->InstanceID) {
                $this->WriteAttributeBoolean('LegacyControl', true);
                $this->LogMessage($this->Translate('Taken over from "Faikin 4 Daikin": control stays allowed.'), KL_NOTIFY);
                break;
            }
        }
        $this->WriteAttributeBoolean('LegacyChecked', true);
    }

    private function RevokeLegacyControl(): void
    {
        $this->WriteAttributeBoolean('LegacyControl', false);
        $this->MaintainValues();
        $this->ReloadForm();
    }

    /** Sends one change to the Faikout. The variable follows the answer of the device, it is not set in advance. */
    private function Control(string $ident, $value): void
    {
        $this->RequireControl();
        [$field] = FaikoutCatalog::CONTROLS[$ident];
        $command = [$field => $this->CommandValue($ident, $value)];
        if ($ident === 'status_temp' && $this->AutoActive()) {
            // Faikout auto sets the target itself from autot → move autot along (as Home Assistant does)
            $command['autot'] = $command['temp'];
        }
        $silent = $ident === 'status_power' && $command['power'] === true && $this->ReadAttributeBoolean('silentModeOnStart');
        if ($silent) {
            $command['fan'] = 'Q'; // option of Kris' module: switch on in night mode
        }
        $this->Publish('command/' . $this->Hostname(), json_encode($command));
        $expected = $this->ExpectedValue($ident, $command[$field]);
        $this->AddPending($ident, $expected);
        if ($silent) {
            $this->AddPending('status_fan', -1);
        }
        $this->ShowControlResult(sprintf($this->Translate('Sent: %s → %s'), $this->ValueName($ident), $this->FormatValue($ident, $expected)));
    }

    /** Value in the form the firmware accepts: true/false, a number, or one letter. */
    private function CommandValue(string $ident, $value)
    {
        $control = FaikoutCatalog::CONTROLS[$ident];
        switch ($control[1]) {
            case 'bool':
                return (bool) $value;
            case 'mode':
                if (!isset(self::MODE_LETTERS[(int) $value])) {
                    throw new Exception(sprintf($this->Translate('Invalid value for %s: %s'), $this->ValueName($ident), (string) $value));
                }
                return self::MODE_LETTERS[(int) $value];
            case 'fan':
                if (!isset(self::FAN_LETTERS[(int) $value])) {
                    throw new Exception(sprintf($this->Translate('Invalid value for %s: %s'), $this->ValueName($ident), (string) $value));
                }
                return self::FAN_LETTERS[(int) $value];
        }
        [, , $min, $max, $step] = $control;
        if (in_array($ident, ['status_temp', 'status_autot'], true)) {
            [$min, $max] = $this->TempRange();
        }
        if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
            throw new Exception(sprintf($this->Translate('%s must be between %s and %s.'), $this->ValueName($ident), (string) $min, (string) $max));
        }
        $number = round((float) $value / $step) * $step;
        return FaikoutCatalog::VALUES[$ident][2] === VARIABLETYPE_INTEGER ? (int) round($number) : round($number, 1);
    }

    /** What the variable will show once the Faikout has taken the command. */
    private function ExpectedValue(string $ident, $sent)
    {
        switch (FaikoutCatalog::CONTROLS[$ident][1]) {
            case 'mode':
                return array_search($sent, self::MODE_LETTERS, true);
            case 'fan':
                return array_search($sent, self::FAN_LETTERS, true);
        }
        return $sent;
    }

    private function AutoActive(): bool
    {
        $enabled = @$this->GetIDForIdent('status_autoe');
        $range = @$this->GetIDForIdent('status_autor');
        return $enabled !== false && $range !== false && GetValue($enabled) === true && GetValue($range) > 0;
    }

    private function PendingList(): array
    {
        $pending = json_decode($this->ReadAttributeString('Pending'), true);
        return is_array($pending) ? $pending : [];
    }

    private function SavePending(array $pending): void
    {
        $this->WriteAttributeString('Pending', json_encode((object) $pending));
        $this->SetTimerInterval('Verify', $pending === [] ? 0 : self::VERIFY_MS);
    }

    private function AddPending(string $ident, $expected): void
    {
        $pending = $this->PendingList();
        $pending[$ident] = ['value' => $expected, 'at' => time(), 'asked' => false];
        $this->SavePending($pending);
    }

    /**
     * Compares pending commands with the reported values: reported → done; no status after a few seconds
     * → ask for it once; still different after VERIFY_MAX → not accepted (message + log).
     */
    private function VerifyPending(): void
    {
        $pending = $this->PendingList();
        $ask = false;
        foreach ($pending as $ident => $entry) {
            $id = @$this->GetIDForIdent($ident);
            if ($id === false) {
                unset($pending[$ident]); // value not selected – nothing to compare with
                continue;
            }
            $current = GetValue($id);
            if ($this->SameValue($current, $entry['value'])) {
                $this->ShowControlResult(sprintf($this->Translate('Accepted: %s → %s'), $this->ValueName($ident), $this->FormatValue($ident, $current)));
                unset($pending[$ident]);
                continue;
            }
            $age = time() - (int) $entry['at'];
            if ($age >= self::VERIFY_MAX) {
                $this->ReportRefusal(sprintf($this->Translate('%s: the air conditioner did not take %s, it reports %s.'),
                    $this->ValueName($ident), $this->FormatValue($ident, $entry['value']), $this->FormatValue($ident, $current)));
                unset($pending[$ident]);
            } elseif ($age >= self::VERIFY_ASK && !$entry['asked'] && $this->ReadAttributeInteger('LastStatus') < (int) $entry['at']) {
                $pending[$ident]['asked'] = true;
                $ask = true;
            }
        }
        if ($ask && $this->Hostname() !== '' && $this->HasActiveParent()) {
            $this->Publish('command/' . $this->Hostname() . '/status', '');
        }
        $this->SavePending($pending);
    }

    /** error/<host>/control {"field", "error"} or failed-set {field: value} for a pending command. */
    /** Returns true if the message was the refusal of a change sent from here. */
    private function RefusedByDevice(string $what, array $payload): bool
    {
        $pending = $this->PendingList();
        if ($pending === []) {
            return false;
        }
        $refused = false;
        foreach (array_keys($pending) as $ident) {
            $field = FaikoutCatalog::CONTROLS[$ident][0] ?? FaikoutCatalog::SETTING_CONTROLS[$ident] ?? '';
            $hit = ($what === 'control' && ($payload['field'] ?? '') === $field) || ($what === 'failed-set' && array_key_exists($field, $payload));
            if ($hit) {
                $reason = (string) ($payload['error'] ?? $this->Translate('the air conditioner refused the change'));
                $this->ReportRefusal(sprintf($this->Translate('%s: not accepted – %s'), $this->ValueName($ident), $reason));
                unset($pending[$ident]);
                $refused = true;
            }
        }
        $this->SavePending($pending);
        return $refused;
    }

    private function ReportRefusal(string $text): void
    {
        $this->LogMessage($text, KL_WARNING);
        $this->ShowControlResult($text);
        $this->PushIfEnabled('Refused', ['{Name}' => IPS_GetName($this->InstanceID), '{Meldung}' => $text]);
    }

    private function ShowControlResult(string $text): void
    {
        $this->SendDebug('Steuern', $text, 0);
        $this->WriteAttributeString('LastControl', date('H:i:s') . ' ' . $text);
        $this->UpdateFormField('ControlResult', 'caption', $this->ReadAttributeString('LastControl'));
    }

    private function SameValue($a, $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return is_numeric($a) && is_numeric($b) && abs((float) $a - (float) $b) < 0.05;
        }
        return $a === $b;
    }

    private function ValueName(string $ident): string
    {
        return $this->Translate(FaikoutCatalog::VALUES[$ident][1]);
    }

    private function FormatValue(string $ident, $value): string
    {
        $kind = FaikoutCatalog::VALUES[$ident][3];
        if (is_bool($value)) {
            return $this->Translate($kind === 'yesno' ? ($value ? 'Yes' : 'No') : ($value ? 'On' : 'Off'));
        }
        if ($kind === 'mode') {
            return $this->Translate(self::MODE_TEXTS[(int) $value] ?? (string) $value);
        }
        if ($kind === 'fan') {
            return $this->Translate(self::FAN_TEXTS[(int) $value] ?? (string) $value);
        }
        if (is_int($value) || is_float($value)) {
            [$suffix, $digits] = self::UNITS[$kind] ?? ['', 0];
            return number_format((float) $value, $digits, ',', '.') . $suffix;
        }
        return (string) $value;
    }

    // ------------------------------------------------------------ own room sensor

    /** Sensor and window contacts: announce them as references and listen to their updates. */
    private function RegisterLinkedVariables(): void
    {
        foreach ($this->GetMessageList() as $sender => $messages) {
            if (in_array(VM_UPDATE, $messages, true)) {
                $this->UnregisterMessage($sender, VM_UPDATE);
            }
        }
        foreach ($this->GetReferenceList() as $reference) {
            $this->UnregisterReference($reference);
        }
        $linked = array_column($this->WindowContacts(), 'id');
        $sensor = $this->ReadPropertyInteger('RoomSensor');
        if ($sensor > 0 && IPS_VariableExists($sensor)) {
            $linked[] = $sensor;
        }
        foreach (array_unique($linked) as $id) {
            $this->RegisterReference($id);
            $this->RegisterMessage($id, VM_UPDATE);
        }
        foreach ($this->PushTargets() as $id) {
            $this->RegisterReference($id);
        }
    }

    /** The own room sensor works only with a valid variable, a hostname and "Allow control". */
    private function RoomSensorActive(): bool
    {
        $sensor = $this->ReadPropertyInteger('RoomSensor');
        return $sensor > 0 && IPS_VariableExists($sensor) && $this->ControlAllowed() && $this->Hostname() !== '';
    }

    /**
     * Desired room temperature. The first time it starts from the setpoint the unit had,
     * so switching the sensor on does not change the temperature in the room.
     */
    private function RoomTarget(?float $deviceSetpoint = null): float
    {
        [$min, $max] = $this->TempRange();
        $target = $this->ReadAttributeFloat('RoomTarget');
        if ($target >= $min && $target <= $max) {
            return $target;
        }
        $start = $deviceSetpoint;
        if ($start === null) {
            $id = @$this->GetIDForIdent('status_temp');
            $start = $id !== false && is_numeric(GetValue($id)) ? (float) GetValue($id) : null;
        }
        if ($start === null || $start < $min || $start > $max) {
            $start = self::ROOM_DEFAULT;
        }
        $start = round($start * 2) / 2;
        $this->WriteAttributeFloat('RoomTarget', $start);
        return $start;
    }

    /** "Target temperature" changed while the module owns it (room sensor or setback): new normal target. */
    private function SetRoomTarget($value): void
    {
        $this->RequireControl();
        $target = (float) $this->CommandValue('status_temp', $value);
        $this->WriteAttributeFloat('RoomTarget', $target);
        $this->StoreValue('status_temp', $target);
        $this->ApplyTarget();
        if ($this->RoomSensorActive()) {
            $this->ShowControlResult(sprintf($this->Translate('Target temperature %s – the Faikout regulates with the room sensor.'),
                $this->FormatValue('status_temp', $target)) . $this->SetbackNote());
        } else {
            $this->ShowControlResult(sprintf($this->Translate('Sent: %s → %s'), $this->ValueName('status_temp'),
                $this->FormatValue('status_temp', $target)) . $this->SetbackNote());
        }
    }

    /**
     * Brings the effective target (normal target ± setback) to the Faikout:
     * with room sensor via command/<host>/control, otherwise as setpoint of the unit.
     * With Faikout auto (which regulates to autot) autot is moved along.
     */
    private function ApplyTarget(): void
    {
        $effective = $this->EffectiveTarget();
        if ($this->AutoActive()) {
            $this->Publish('command/' . $this->Hostname(), json_encode(['autot' => $effective]));
            $this->AddPending('status_autot', $effective);
        }
        if ($this->RoomSensorActive()) {
            $this->SendRoomControl(true, true);
            return;
        }
        if ($this->Hostname() === '' || !$this->HasActiveParent()) {
            return;
        }
        $this->WriteAttributeFloat('LastUnitCommand', $effective);
        $this->Publish('command/' . $this->Hostname(), json_encode(['temp' => $effective]));
        $this->AddPending('status_unit_temp', $effective);
    }

    /** Normal target ± setback, within the range of the unit; window open and "turn down": minimum (cooling: maximum). */
    private function EffectiveTarget(): float
    {
        [$min, $max] = $this->TempRange();
        if ($this->ReadAttributeBoolean('WindowLowered') && $this->WindowLowerConfigured()) {
            return $this->Cooling() ? $max : $min;
        }
        return max($min, min($max, $this->RoomTarget() + $this->SetbackOffset()));
    }

    /** Keeps "Target temperature" on the desired room temperature; with Faikout auto it follows autot. */
    private function FollowRoomTarget(array $payload): void
    {
        [$min, $max] = $this->TempRange();
        $offset = $this->SetbackOffset();
        $autot = $payload['autot'] ?? null;
        $device = isset($payload['temp']) && is_numeric($payload['temp']) ? (float) $payload['temp'] : null;
        if ($this->ReadAttributeBoolean('WindowLowered')) {
            // autot / setpoint are turned down for the open window – they say nothing about the normal target
        } elseif (is_numeric($autot) && (float) $autot >= $min && (float) $autot <= $max && $this->AutoActive()) {
            $this->WriteAttributeFloat('RoomTarget', $this->Clamp((float) $autot - $offset));
        } elseif ($device !== null && !$this->RoomSensorActive() && $this->ReadAttributeFloat('RoomTarget') > 0
            && abs($device - $this->ReadAttributeFloat('LastUnitCommand')) > 0.05) {
            // Without room sensor the unit keeps its setpoint: a change by remote control is the new target
            $this->WriteAttributeFloat('RoomTarget', $this->Clamp($device - $offset));
            $this->WriteAttributeFloat('LastUnitCommand', $device);
        }
        $this->StoreValue('status_temp', $this->RoomTarget($device === null ? null : $device - $offset));
    }

    private function Clamp(float $value): float
    {
        [$min, $max] = $this->TempRange();
        return max($min, min($max, round($value * 2) / 2));
    }

    /**
     * Sends room temperature and desired temperature to the Faikout (command/<host>/control).
     * $force = also an unchanged value (every minute); otherwise at most every ROOM_MIN_GAP seconds.
     * $targetChanged = the desired temperature was changed (must reach the Faikout also without sensor value).
     */
    private function SendRoomControl(bool $force = false, bool $targetChanged = false): void
    {
        if (!$this->RoomSensorActive() || !$this->HasActiveParent()) {
            return;
        }
        if ($this->ReadAttributeInteger('WindowFanMode') > 0) {
            // Fan only for an open window: the Faikout must not regulate (and not switch the mode) meanwhile
            $this->SetRoomInfo($this->Translate('Paused: window open, fan only.'));
            return;
        }
        $this->EnsureLockMode();
        if (!$force && time() - (int) $this->GetBuffer('RoomSent') < self::ROOM_MIN_GAP) {
            return;
        }
        $target = $this->EffectiveTarget();
        [$temperature, $problem] = $this->RoomSensorReading();
        if ($temperature === null) {
            $this->RoomSensorFailed($problem, $target, $targetChanged);
            return;
        }
        if ($this->ReadAttributeBoolean('RoomFallback')) {
            $this->WriteAttributeBoolean('RoomFallback', false);
            $this->LogMessage($this->Translate('Room sensor sends values again – the Faikout regulates with the room sensor.'), KL_MESSAGE);
        }
        $this->Publish('command/' . $this->Hostname() . '/control', json_encode(['env' => $temperature, 'target' => $target]));
        $this->SetBuffer('RoomSent', (string) time());
        $this->SetRoomInfo(sprintf($this->Translate('Sent at %s: room %s, target %s'), date('H:i:s'),
            $this->FormatValue('status_home', $temperature), $this->FormatValue('status_temp', $target)) . $this->SetbackNote());
    }

    /**
     * No usable sensor value: tell the Faikout once (target without "env") so it regulates with the sensor
     * of the unit at once; then send nothing, after tcontrol it sets the unit to the desired temperature.
     */
    private function RoomSensorFailed(string $problem, float $target, bool $targetChanged): void
    {
        $first = !$this->ReadAttributeBoolean('RoomFallback');
        if ($first || $targetChanged) {
            $this->Publish('command/' . $this->Hostname() . '/control', json_encode(['target' => $target]));
            $this->SetBuffer('RoomSent', (string) time());
        }
        if ($first) {
            $this->WriteAttributeBoolean('RoomFallback', true);
            $this->LogMessage(sprintf($this->Translate('Room sensor: %s – the air conditioner regulates with its own sensor.'), $problem), KL_WARNING);
        }
        $this->SetRoomInfo(sprintf($this->Translate('Own sensor of the unit: %s.'), $problem));
    }

    /**
     * With an external sensor the Faikout switches between heating and cooling by itself (Faikout.c controlstart).
     * That works against a tiled stove and breaks multi-split (indoor units in different modes → unit stops).
     * So once per activation of the room sensor the setting "lockmode" is switched on; it can be switched off again
     * under "Settings of the Faikout".
     */
    private function EnsureLockMode(): void
    {
        if ($this->ReadAttributeBoolean('LockModeSet')) {
            return;
        }
        $this->WriteAttributeBoolean('LockModeSet', true);
        if (($this->KnownSettings()['lockmode'] ?? false) === true) {
            return;
        }
        $this->Publish('setting/' . $this->Hostname(), json_encode(['lockmode' => true]));
        $this->Publish('setting/' . $this->Hostname(), '');
        $this->LogMessage($this->Translate('Room sensor: heating/cooling is no longer switched automatically (Faikout setting "lockmode" switched on).'), KL_MESSAGE);
    }

    /** [temperature or null, reason] – an old or implausible value is not sent. */
    private function RoomSensorReading(): array
    {
        $id = $this->ReadPropertyInteger('RoomSensor');
        $minutes = max(1, $this->ReadPropertyInteger('RoomSensorTimeout'));
        if (time() - (int) IPS_GetVariable($id)['VariableUpdated'] > $minutes * 60) {
            return [null, sprintf($this->Translate('the room sensor has not sent a value for more than %d minutes'), $minutes)];
        }
        $value = GetValue($id);
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return [null, $this->Translate('the room sensor variable does not contain a number')];
        }
        $temperature = round((float) $value, 1);
        if ($temperature < self::ROOM_MIN || $temperature > self::ROOM_MAX) {
            return [null, sprintf($this->Translate('%s is not a plausible room temperature'), $this->FormatValue('status_home', $temperature))];
        }
        return [$temperature, ''];
    }

    private function SetRoomInfo(string $text): void
    {
        $this->SendDebug('Raumfühler', $text, 0);
        $this->WriteAttributeString('RoomInfo', $text);
        $this->UpdateFormField('RoomSensorInfo', 'caption', $this->RoomSensorInfoText());
    }

    private function RoomSensorInfoText(): string
    {
        $sensor = $this->ReadPropertyInteger('RoomSensor');
        if ($sensor === 0) {
            return $this->Translate('No room sensor selected – the air conditioner uses its own sensor.');
        }
        if (!IPS_VariableExists($sensor)) {
            return $this->Translate('The selected room sensor variable does not exist.');
        }
        if (!$this->ControlAllowed()) {
            return $this->Translate('Not active: tick "Allow control" above.');
        }
        $info = $this->ReadAttributeString('RoomInfo');
        return $info !== '' ? $info : $this->Translate('Waiting for the first transmission.');
    }

    // ------------------------------------------------------------ setback and target range

    /** The module keeps "Target temperature" itself (room sensor, setback or "turn down" for windows set up). */
    private function ModuleOwnsTarget(): bool
    {
        return $this->RoomSensorActive() || $this->SetbackConfigured() || $this->WindowLowerConfigured();
    }

    private function WindowLowerConfigured(): bool
    {
        return in_array($this->ReadPropertyInteger('WindowAction'), [1, 3], true) && $this->WindowContacts() !== []
            && $this->ControlAllowed() && $this->Hostname() !== '';
    }

    private function WindowFanConfigured(): bool
    {
        return in_array($this->ReadPropertyInteger('WindowAction'), [2, 3], true) && $this->WindowContacts() !== []
            && $this->ControlAllowed() && $this->Hostname() !== '';
    }

    /**
     * Fan only for the window that is open now? Option 3 (muckel, 12.12.2026) uses it only while cooling:
     * on a multi-split no indoor unit can go to fan only while another one is heating – there it turns down instead.
     */
    private function WindowUsesFan(): bool
    {
        return $this->WindowFanConfigured() && ($this->ReadPropertyInteger('WindowAction') === 2 || $this->Cooling());
    }

    private function Cooling(): bool
    {
        return in_array($this->CurrentMode(), [FaikoutCatalog::MODES['C'], FaikoutCatalog::MODES['D']], true);
    }

    private function SetbackConfigured(): bool
    {
        return $this->ReadPropertyFloat('SetbackDelta') > 0 && $this->ControlAllowed() && $this->Hostname() !== '';
    }

    private function SetbackActive(): bool
    {
        return $this->SetbackConfigured() && $this->ReadAttributeBoolean('SetbackOn');
    }

    /** Heating: lower the target; cooling and drying: raise it. */
    private function SetbackOffset(): float
    {
        if (!$this->SetbackActive()) {
            return 0.0;
        }
        $delta = $this->ReadPropertyFloat('SetbackDelta');
        return $this->Cooling() ? $delta : -$delta;
    }

    private function CurrentMode(): ?int
    {
        $id = @$this->GetIDForIdent('status_mode');
        return $id === false ? null : (int) GetValue($id);
    }

    private function SetSetback(bool $on): void
    {
        $this->RequireControl();
        if (!$this->SetbackConfigured()) {
            throw new Exception($this->Translate('Setback: enter by how many degrees under "Setback" in the instance first.'));
        }
        $this->WriteAttributeBoolean('SetbackOn', $on);
        if (@$this->GetIDForIdent('setback') !== false) {
            $this->SetValue('setback', $on);
        }
        $this->ApplyTarget();
        $text = $on ? $this->Translate('Setback on – the air conditioner now regulates to %s.') : $this->Translate('Setback off – back to %s.');
        $this->ShowControlResult(sprintf($text, $this->FormatValue('status_temp', $this->EffectiveTarget())));
    }

    /** Setback was on, but the function was removed (value 0, control withdrawn): back to the normal target. */
    private function EndSetbackWithoutFunction(): void
    {
        $this->WriteAttributeBoolean('SetbackOn', false);
        $this->RestoreUnitTarget();
    }

    /** A function that moved the setpoint of the unit was removed: set the unit back to the normal target. */
    private function RestoreUnitTarget(): void
    {
        $target = $this->ReadAttributeFloat('RoomTarget');
        if ($target > 0 && $this->ControlAllowed() && !$this->RoomSensorActive() && $this->Hostname() !== '' && $this->HasActiveParent()) {
            $this->Publish('command/' . $this->Hostname(), json_encode(['temp' => $target]));
        }
    }

    private function SetbackNote(): string
    {
        return $this->SetbackActive() ? ' ' . sprintf($this->Translate('(setback active: %s)'), $this->FormatValue('status_temp', $this->EffectiveTarget())) : '';
    }

    /**
     * Range of the target temperature: t.min/t.max of the Faikout if reported, otherwise 16–32.
     * The name in setting/<host> is not documented – "tmin", "t.min" and {"t": {"min"}} are accepted.
     */
    private function TempRange(): array
    {
        [, , $min, $max] = FaikoutCatalog::CONTROLS['status_temp'];
        $known = $this->KnownSettings();
        if (isset($known['tmin'], $known['tmax'])) {
            $low = (float) $known['tmin'];
            $high = (float) $known['tmax'];
            if ($low >= 10 && $high <= 35 && $low < $high) {
                return [$low, $high];
            }
        }
        return [$min, $max];
    }

    // ------------------------------------------------------------ window contacts

    /**
     * Selected window contacts that exist: [['id' => …, 'open' => [values meaning open] or [] = automatic], …]
     * Yes/no contacts: "Inverted" → open when false. Contacts with several states: column "OpenValues",
     * comma separated (e.g. "2", "1,2", "offen,gekippt"); empty = any number above 0 / "open" texts.
     */
    private function WindowContacts(): array
    {
        $contacts = [];
        foreach ($this->ListRows('WindowContacts') as $row) {
            // "OpenValues" = false/0 comes from an early Build 6 form and means the same as "Inverted"
            $inverted = !empty($row['Inverted']) || in_array(strtolower(trim((string) ($row['OpenValues'] ?? ''))), ['false', '0'], true);
            $contacts[] = ['id' => (int) $row['VariableID'], 'open' => $inverted ? ['false'] : []];
        }
        foreach ($this->ListRows('WindowValueContacts') as $row) {
            $values = preg_split('/[,;]/', (string) ($row['OpenValues'] ?? ''));
            $values = array_values(array_filter(array_map(fn ($v) => strtolower(trim($v)), $values), 'strlen'));
            $contacts[] = ['id' => (int) $row['VariableID'], 'open' => $values];
        }
        return $contacts;
    }

    /** Rows of a list property whose variable exists */
    private function ListRows(string $property): array
    {
        $rows = json_decode($this->ReadPropertyString($property), true);
        return array_values(array_filter(is_array($rows) ? $rows : [], function ($row) {
            $id = (int) ($row['VariableID'] ?? 0);
            return $id > 0 && IPS_VariableExists($id);
        }));
    }

    private function WindowOpen(): bool
    {
        foreach ($this->WindowContacts() as $contact) {
            if ($this->ContactOpen(GetValue($contact['id']), $contact['open'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Automatic: true, a number above 0 or a text such as "offen"/"gekippt" is open.
     * With values given: open if the current value is one of them (numbers compared as numbers).
     */
    private function ContactOpen($value, array $openValues): bool
    {
        if ($openValues === []) {
            if (is_bool($value)) {
                return $value;
            }
            if (is_int($value) || is_float($value) || is_numeric($value)) {
                return (float) $value > 0;
            }
            return in_array(strtolower(trim((string) $value)), self::OPEN_WORDS, true);
        }
        foreach ($openValues as $open) {
            if (is_bool($value)) {
                if (($value && in_array($open, ['true', '1'], true)) || (!$value && in_array($open, ['false', '0'], true))) {
                    return true;
                }
            } elseif ((is_int($value) || is_float($value) || is_numeric($value)) && is_numeric($open)) {
                if ((float) $value === (float) $open) {
                    return true;
                }
            } elseif (strtolower(trim((string) $value)) === $open) {
                return true;
            }
        }
        return false;
    }

    /** A contact changed (or the configuration): start the waiting time, or switch on again when all are closed. */
    private function EvaluateWindows(): void
    {
        if ($this->WindowContacts() === []) {
            $this->SetTimerInterval('Window', 0);
            $this->WriteAttributeBoolean('WindowPaused', false);
            $this->WriteAttributeBoolean('WindowOverride', false);
            $this->WriteAttributeBoolean('WindowLowered', false);
            return; // a pending "fan only" is ended by ApplyChanges (WindowFanConfigured)
        }
        $open = $this->WindowOpen();
        $this->StoreValue('window_open', $open);
        if (!$open) {
            $this->SetTimerInterval('Window', 0);
            $this->WriteAttributeBoolean('WindowOverride', false);
            if ($this->ReadAttributeBoolean('WindowPaused')) {
                $this->WriteAttributeBoolean('WindowPaused', false);
                $this->SwitchForWindow(true, $this->Translate('All windows closed – air conditioner switched on again.'));
            }
            if ($this->ReadAttributeBoolean('WindowLowered')) {
                $this->WriteAttributeBoolean('WindowLowered', false);
                $this->ApplyTarget();
                $this->ShowControlResult(sprintf($this->Translate('All windows closed – back to %s.'), $this->FormatValue('status_temp', $this->EffectiveTarget())));
            }
            if ($this->ReadAttributeInteger('WindowFanMode') > 0) {
                $this->EndWindowFan($this->Translate('All windows closed – back to %s.'));
            }
        } elseif (!$this->ReadAttributeBoolean('WindowPaused') && !$this->ReadAttributeBoolean('WindowOverride')
            && !$this->ReadAttributeBoolean('WindowLowered') && $this->ReadAttributeInteger('WindowFanMode') === 0
            && $this->GetTimerInterval('Window') === 0) {
            $delay = max(0, $this->ReadPropertyInteger('WindowDelay'));
            if ($delay === 0) {
                $this->WindowTimer();
                return;
            }
            $this->SetTimerInterval('Window', $delay * 1000);
        }
        $this->UpdateFormField('WindowInfo', 'caption', $this->WindowInfoText());
    }

    /** Waiting time over: still open and switched on → switch off and remember it. */
    private function WindowTimer(): void
    {
        $this->SetTimerInterval('Window', 0);
        if (!$this->WindowOpen() || $this->ReadAttributeBoolean('WindowPaused') || $this->ReadAttributeBoolean('WindowOverride')
            || $this->ReadAttributeBoolean('WindowLowered') || $this->ReadAttributeInteger('WindowFanMode') > 0
            || !$this->ControlAllowed()) {
            return;
        }
        if ($this->WindowUsesFan()) {
            $this->StartWindowFan();
            $this->UpdateFormField('WindowInfo', 'caption', $this->WindowInfoText());
            return;
        }
        if ($this->WindowLowerConfigured()) {
            // Keep the unit running (flaps stay open), but no heating/cooling while the window is open
            $this->WriteAttributeBoolean('WindowLowered', true);
            $this->ApplyTarget();
            $this->ShowControlResult(sprintf($this->Translate('Window open – air conditioner turned down to %s.'), $this->FormatValue('status_temp', $this->EffectiveTarget())));
            $this->UpdateFormField('WindowInfo', 'caption', $this->WindowInfoText());
            return;
        }
        $power = @$this->GetIDForIdent('status_power');
        if ($power !== false && GetValue($power) === true
            && $this->SwitchForWindow(false, $this->Translate('Window open – air conditioner switched off.'))) {
            $this->WriteAttributeBoolean('WindowPaused', true);
            $this->WriteAttributeInteger('WindowPausedAt', time());
        }
        $this->UpdateFormField('WindowInfo', 'caption', $this->WindowInfoText());
    }

    /**
     * "Fan only" while a window is open (muckel, 06.12.2026): the unit keeps running without heating or cooling,
     * so the flaps do not open and close with every window. Only when it is on and not in fan mode already.
     */
    private function StartWindowFan(): void
    {
        $power = @$this->GetIDForIdent('status_power');
        $mode = $this->CurrentMode();
        $fan = FaikoutCatalog::MODES['F'];
        if ($power === false || GetValue($power) !== true || $mode === null || $mode === $fan || !in_array($mode, FaikoutCatalog::MODES, true)) {
            return;
        }
        try {
            $this->Control('status_mode', $fan);
        } catch (Exception $e) {
            $this->LogMessage(sprintf($this->Translate('Window contact: could not switch – %s'), $e->getMessage()), KL_WARNING);
            return;
        }
        $this->WriteAttributeInteger('WindowFanMode', $mode);
        $this->ShowControlResult($this->Translate('Window open – air conditioner switched to fan only.'));
    }

    /** Back to the mode from before "fan only" – unless somebody has chosen another mode meanwhile. */
    private function EndWindowFan(string $text): void
    {
        $mode = $this->ReadAttributeInteger('WindowFanMode');
        $this->WriteAttributeInteger('WindowFanMode', 0);
        if ($mode > 0 && $this->CurrentMode() === FaikoutCatalog::MODES['F'] && $this->ControlAllowed()) {
            try {
                $this->Control('status_mode', $mode);
                $this->ShowControlResult(sprintf($text, $this->FormatValue('status_mode', $mode)));
            } catch (Exception $e) {
                $this->LogMessage(sprintf($this->Translate('Window contact: could not switch – %s'), $e->getMessage()), KL_WARNING);
            }
        }
        $this->SendRoomControl(true);
    }

    /** Another mode chosen by hand during "fan only": respect it, nothing to restore. */
    private function WindowFanChangedByHand(): void
    {
        $this->WriteAttributeInteger('WindowFanMode', 0);
        if ($this->WindowOpen()) {
            $this->WriteAttributeBoolean('WindowOverride', true);
            $this->ShowControlResult($this->Translate('Mode changed by hand while a window is open – the window contact waits until all windows are closed.'));
        }
        $this->SendRoomControl(true);
        $this->UpdateFormField('WindowInfo', 'caption', $this->WindowInfoText());
    }

    private function SwitchForWindow(bool $on, string $text): bool
    {
        try {
            $this->Control('status_power', $on);
        } catch (Exception $e) {
            $this->LogMessage(sprintf($this->Translate('Window contact: could not switch – %s'), $e->getMessage()), KL_WARNING);
            return false;
        }
        $this->ShowControlResult($text);
        return true;
    }

    /** Switched on by hand while the module had switched off for an open window: respect it until all are closed. */
    private function PowerOnReported(): void
    {
        if (!$this->ReadAttributeBoolean('WindowPaused') || time() - $this->ReadAttributeInteger('WindowPausedAt') <= self::WINDOW_GRACE) {
            return;
        }
        $this->WriteAttributeBoolean('WindowPaused', false);
        if ($this->WindowOpen()) {
            $this->WriteAttributeBoolean('WindowOverride', true);
            $this->ShowControlResult($this->Translate('Switched on by hand while a window is open – the window contact waits until all windows are closed.'));
        }
        $this->UpdateFormField('WindowInfo', 'caption', $this->WindowInfoText());
    }

    private function WindowInfoText(): string
    {
        if ($this->WindowContacts() === []) {
            return $this->Translate('No window contact selected.');
        }
        if (!$this->ControlAllowed()) {
            return $this->Translate('Not active: tick "Allow control" above.');
        }
        if ($this->ReadAttributeBoolean('WindowPaused')) {
            return $this->Translate('Switched off by the window contact – switches on again when all windows are closed.');
        }
        if ($this->ReadAttributeBoolean('WindowLowered')) {
            return $this->Translate('Turned down by the window contact – back to the target temperature when all windows are closed.');
        }
        if ($this->ReadAttributeInteger('WindowFanMode') > 0) {
            return $this->Translate('Switched to fan only by the window contact – back to the previous mode when all windows are closed.');
        }
        if ($this->ReadAttributeBoolean('WindowOverride')) {
            return $this->Translate('Changed by hand while a window is open.');
        }
        if (!$this->WindowOpen()) {
            return $this->Translate('All windows closed.');
        }
        if ($this->GetTimerInterval('Window') > 0) {
            $delay = $this->ReadPropertyInteger('WindowDelay');
            switch ($this->ReadPropertyInteger('WindowAction')) {
                case 1:
                    return sprintf($this->Translate('Window open – turning down after %d s unless it is closed.'), $delay);
                case 2:
                    return sprintf($this->Translate('Window open – fan only after %d s unless it is closed.'), $delay);
                case 3:
                    return $this->Cooling()
                        ? sprintf($this->Translate('Window open – fan only after %d s unless it is closed.'), $delay)
                        : sprintf($this->Translate('Window open – turning down after %d s unless it is closed.'), $delay);
                default:
                    return sprintf($this->Translate('Window open – switching off after %d s unless it is closed.'), $delay);
            }
        }
        return $this->Translate('Window open.');
    }

    // ------------------------------------------------------------ selection

    /** Saved selection per ident (missing = default of the catalog). */
    private function Selection(): array
    {
        if ($this->selection !== null) {
            return $this->selection;
        }
        $saved = json_decode($this->ReadPropertyString('ValueSelection'), true);
        $selection = [];
        foreach (is_array($saved) ? $saved : [] as $row) {
            if (isset($row['Ident'], FaikoutCatalog::VALUES[$row['Ident']])) {
                $selection[$row['Ident']] = (bool) ($row['Show'] ?? false);
            }
        }
        return $this->selection = $selection;
    }

    private function IsShown(string $ident): bool
    {
        return $this->Selection()[$ident] ?? FaikoutCatalog::VALUES[$ident][5];
    }

    private function IsSeen(string $ident): bool
    {
        // Module options only matter once control is allowed
        if (in_array($ident, FaikoutCatalog::ALWAYS_SEEN, true)) {
            return $this->ControlAllowed();
        }
        if ($ident === 'status_unit_temp') {
            return $this->ModuleOwnsTarget() && in_array($ident, $this->SeenList(), true);
        }
        if ($ident === 'setback') {
            return $this->SetbackConfigured();
        }
        if ($ident === 'window_open') {
            return $this->WindowContacts() !== [];
        }
        return in_array($ident, $this->SeenList(), true);
    }

    private function SeenList(): array
    {
        $seen = json_decode($this->ReadAttributeString('SeenValues'), true);
        return is_array($seen) ? $seen : [];
    }

    private function MarkSeen(string $ident): void
    {
        $seen = $this->SeenList();
        if (!in_array($ident, $seen, true)) {
            $seen[] = $ident;
            $this->WriteAttributeString('SeenValues', json_encode($seen));
        }
    }

    private function IsArchived(string $ident): bool
    {
        $id = @$this->GetIDForIdent($ident);
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE);
        return $id !== false && $archives !== [] && AC_GetLoggingStatus($archives[0], $id);
    }

    private function SelectionRows(): array
    {
        $rows = [];
        foreach (FaikoutCatalog::VALUES as $ident => [$group, $name]) {
            $id = @$this->GetIDForIdent($ident);
            if ($id !== false) {
                $value = GetValueFormatted($id);
            } else {
                $value = $this->IsSeen($ident) ? '' : $this->Translate('not reported yet');
            }
            $rows[] = [
                'Show'    => $this->IsShown($ident),
                'Group'   => $this->Translate($group),
                'Name'    => $this->Translate($name),
                'Value'   => $value,
                'Archive' => $this->IsArchived($ident) ? $this->Translate('archived – stays') : '',
                'Ident'   => $ident
            ];
        }
        return $rows;
    }

    // ------------------------------------------------------------ form

    private function FillForm(array $items): array
    {
        foreach ($items as &$item) {
            if (isset($item['items'])) {
                $item['items'] = $this->FillForm($item['items']);
            }
            switch ($item['name'] ?? '') {
                case 'ValueSelection':
                    $item['values'] = $this->SelectionRows();
                    break;
                case 'Overview':
                    $item['caption'] = $this->OverviewText();
                    break;
                case 'DeviceInfo':
                    $item['caption'] = $this->DeviceInfoText();
                    break;
                case 'ControlResult':
                    $item['caption'] = $this->ReadAttributeString('LastControl');
                    break;
                case 'DevReporting':
                case 'DevLivestatus':
                case 'DevHA':
                case 'DevLockmode':
                    $values = $this->SettingFieldValues();
                    if (array_key_exists($item['name'], $values)) {
                        $item['value'] = $values[$item['name']];
                    }
                    if ($item['name'] === 'DevHA') {
                        $item['enabled'] = isset($this->KnownSettings()['read']); // group "ha" needs the read values
                    }
                    break;
                case 'DevHeatOver':
                case 'DevHeatBack':
                case 'DevCoolOver':
                case 'DevCoolBack':
                case 'DevTMin':
                case 'DevTMax':
                case 'DevTHeatMax':
                case 'DevTCoolMin':
                    $item['value'] = $this->SettingFieldValues()[$item['name']];
                    $item['enabled'] = isset($this->KnownSettings()['read']);
                    break;
                case 'SendControl':
                    $item['enabled'] = isset($this->KnownSettings()['read']);
                    break;
                case 'ControlInfo':
                    $item['caption'] = $this->ControlInfoText();
                    break;
                case 'RoomSensorInfo':
                    $item['caption'] = $this->RoomSensorInfoText();
                    break;
                case 'WindowInfo':
                    $item['caption'] = $this->WindowInfoText();
                    break;
                case 'PushRowUnreachable':
                case 'PushRowError':
                case 'PushRowRefused':
                    $item = $this->PushElements(substr($item['name'], 7));
                    break;
                case 'PushTarget1Kind':
                case 'PushTarget2Kind':
                    $item['caption'] = $this->TargetKindText($this->ReadPropertyInteger(substr($item['name'], 0, 11)));
                    break;
                case 'LegacyInfo':
                case 'RevokeLegacy':
                    $item['visible'] = $this->ReadAttributeBoolean('LegacyControl');
                    break;
            }
        }
        unset($item);
        return $items;
    }

    private function OverviewText(): string
    {
        if ($this->Hostname() === '') {
            return $this->Translate('Enter the hostname of the Faikout to start.');
        }
        if (!$this->HasActiveParent()) {
            return $this->Translate('The MQTT server is not active. Select or open the MQTT server via "Change gateway" at the top.');
        }
        $last = $this->ReadAttributeInteger('LastMessage');
        if ($last === 0) {
            return sprintf($this->Translate('No message from "%s" yet. Check the MQTT settings in the web interface of the Faikout (server = IP address of Symcon).'), $this->Hostname());
        }
        return sprintf($this->Translate('Last message: %s'), date('d.m.Y H:i:s', $last));
    }

    private function DeviceInfoText(): string
    {
        $parts = [];
        $id = $this->DeviceID();
        if ($id !== '') {
            $parts[] = sprintf($this->Translate('Device ID %s'), $id);
        }
        $settings = $this->KnownSettings();
        if (isset($settings['reporting'])) {
            $parts[] = sprintf($this->Translate('report every %d s'), (int) $settings['reporting']);
        }
        if (array_key_exists('livestatus', $settings)) {
            $parts[] = $settings['livestatus'] ? $this->Translate('live status on') : $this->Translate('live status off');
        }
        return $parts === [] ? '' : implode(' · ', $parts);
    }

    // ------------------------------------------------------------ helpers

    private function Refresh(): void
    {
        if ($this->Hostname() === '') {
            return;
        }
        if (!$this->HasActiveParent()) {
            $this->SetStatusIfChanged(self::STATUS_NO_PARENT);
            return;
        }
        $last = $this->ReadAttributeInteger('LastMessage');
        if ($last > 0 && time() - $last > self::SILENCE_MAX) {
            $this->SetStatusIfChanged(self::STATUS_SILENT);
        } elseif ($this->GetStatus() === self::STATUS_NO_PARENT) {
            $this->SetStatus(102);
        }
        $this->NotifyReachability();
        // Without "livestatus" the Faikout sends state/<host>/status only on mode changes → ask for it
        if (time() - $this->ReadAttributeInteger('LastStatus') >= self::STATUS_AGE) {
            $this->Publish('command/' . $this->Hostname() . '/status', '');
        }
        // The Faikout needs the room temperature regularly, otherwise it uses its own sensor again
        $this->SendRoomControl(true);
    }

    private function Publish(string $topic, string $payload): void
    {
        $this->SendDebug('Sende ' . $topic, $payload, 0);
        $this->SendDataToParent(json_encode([
            'DataID'           => self::MQTT_TX,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => $topic,
            'Payload'          => mb_convert_encoding($payload, 'UTF-8', 'ISO-8859-1') // one character per byte, as the MQTT server expects it
        ]));
    }

    private function DecodePayload(string $raw)
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        return json_decode($raw, true) ?? $raw;
    }

    /**
     * The MQTT server hands over every byte of the payload as one character, so "Büro" arrives as "BÃ¼ro"
     * (still valid JSON – decoding first would keep the wrong text). Turn it back into UTF-8 where that fits.
     */
    private static function Text(string $raw): string
    {
        if (!preg_match('/[\x80-\xFF]/', $raw)) {
            return $raw;
        }
        $text = @mb_convert_encoding($raw, 'ISO-8859-1', 'UTF-8');
        // a "?" more than before = a character beyond one byte, so the text was not delivered byte by byte
        return is_string($text) && substr_count($text, '?') === substr_count($raw, '?') && mb_check_encoding($text, 'UTF-8') ? $text : $raw;
    }

    private function ShortText($payload, string $raw): string
    {
        if (!is_array($payload)) {
            return $raw;
        }
        $parts = [];
        foreach ($payload as $key => $value) {
            $parts[] = $key . ' = ' . (is_scalar($value) ? var_export($value, true) : json_encode($value));
        }
        return implode(', ', $parts);
    }

    /** Topic part matches the hostname or the device ID (case-insensitive like the firmware's MAC). */
    private function IsOwnTarget(string $target): bool
    {
        $host = $this->Hostname();
        $id = $this->DeviceID();
        return ($host !== '' && strcasecmp($target, $host) === 0) || ($id !== '' && strcasecmp($target, $id) === 0);
    }

    /** Lets through messages whose topic contains the hostname or device ID; the exact check is done in ReceiveData. */
    private function ReceiveFilter(string $host, string $id): string
    {
        $names = array_filter([$host, $id], static function (string $name): bool {
            return $name !== '';
        });
        if ($names === []) {
            return '.*"Topic":"-nothing-".*';
        }
        $variants = [];
        foreach ($names as $name) {
            // The firmware may write the device ID in upper or lower case
            $variants[] = preg_quote($name, '/');
            $variants[] = preg_quote(strtolower($name), '/');
            $variants[] = preg_quote(strtoupper($name), '/');
        }
        return '.*(' . implode('|', array_unique($variants)) . ').*';
    }

    /**
     * Not reachable (Faikout offline, silent, or the air conditioner does not answer) and reachable again:
     * each reported once – as a message in the message window of Symcon (property NotifyOffline) and/or as a
     * push message (switch "Unreachable"). Status and variables are unaffected by both options.
     */
    private function NotifyReachability(): void
    {
        $before = $this->ReadAttributeString('NotifiedProblem');
        $problem = $this->ReachabilityProblem();
        if (($problem === '') === ($before === '')) {
            return; // nothing new: still fine, or already reported
        }
        $this->WriteAttributeString('NotifiedProblem', $problem);
        $log = $this->ReadPropertyBoolean('NotifyOffline');
        if ($problem === '') {
            if ($log) {
                $this->LogMessage($this->Translate('Faikout and air conditioner are reachable again.'), KL_NOTIFY);
            }
            return; // the push message is for the problem only
        }
        if ($log) {
            switch ($problem) {
                case 'offline':
                    $this->LogMessage($this->Translate('The Faikout is offline (no connection to the MQTT server).'), KL_WARNING);
                    break;
                case 'silent':
                    $this->LogMessage(sprintf($this->Translate('The Faikout has not sent anything for more than %d minutes.'), intdiv(self::SILENCE_MAX, 60)), KL_WARNING);
                    break;
                default:
                    $this->LogMessage($this->Translate('The air conditioner does not answer the Faikout.'), KL_WARNING);
            }
        }
        $this->PushIfEnabled('Unreachable', ['{Name}' => IPS_GetName($this->InstanceID), '{Grund}' => $this->ReasonText($problem), '{Seit}' => date('H:i')]);
    }

    private function ReasonText(string $problem): string
    {
        switch ($problem) {
            case 'silent':
                return $this->Translate('The Faikout sends nothing');
            case 'unit':
                return $this->Translate('The air conditioner does not answer');
            default:
                return $this->Translate('The Faikout is offline');
        }
    }

    /** '' = reachable, otherwise 'offline' (last will), 'silent' (no message) or 'unit' (Faikout up, unit does not answer) */
    private function ReachabilityProblem(): string
    {
        if ($this->Hostname() === '') {
            return '';
        }
        if ($this->GetStatus() === self::STATUS_SILENT) {
            return 'silent';
        }
        foreach (['state_up' => 'offline', 'status_online' => 'unit'] as $ident => $problem) {
            $id = @$this->GetIDForIdent($ident);
            if ($id !== false && IPS_GetVariable($id)['VariableUpdated'] > 0 && GetValue($id) === false) {
                return $problem;
            }
        }
        return '';
    }

    // ------------------------------------------------------------ push messages

    /** Selected targets that exist. */
    private function PushTargets(?array $ids = null): array
    {
        $ids = $ids ?? [$this->ReadPropertyInteger('PushTarget1'), $this->ReadPropertyInteger('PushTarget2')];
        return array_values(array_unique(array_filter($ids, static function ($id): bool {
            return is_int($id) && $id >= 10000 && IPS_InstanceExists($id);
        })));
    }

    /** What a target is: 'webfront', 'pushover', 'tile' (tile visualization) or '' (not supported). */
    private function TargetKind(int $id): string
    {
        if ($id < 10000 || !IPS_InstanceExists($id)) {
            return '';
        }
        $module = IPS_GetInstance($id)['ModuleInfo'];
        $guid = (string) ($module['ModuleID'] ?? '');
        $name = (string) ($module['ModuleName'] ?? '');
        if ($guid === self::WEBFRONT || stripos($name, 'WebFront') !== false) {
            return 'webfront';
        }
        if ($guid === self::PUSHOVER || stripos($name, 'Pushover') !== false) {
            return 'pushover';
        }
        return stripos($name, 'Visu') !== false || stripos($name, 'Tile') !== false || stripos($name, 'Kachel') !== false ? 'tile' : '';
    }

    /** Text next to a target field: what the module recognised. */
    private function TargetKindText(int $id): string
    {
        if ($id < 10000) {
            return '';
        }
        switch ($this->TargetKind($id)) {
            case 'tile':
                return $this->Translate('tile visualization');
            case 'webfront':
                return 'WebFront';
            case 'pushover':
                return 'Pushover';
            default:
                return $this->Translate('is not supported');
        }
    }

    /**
     * Sends a push message to the targets of this instance. Symcon sends it to all devices of a visualization
     * that have "Receive notifications" ticked, Pushover to the devices of the Pushover account.
     * Returns the names it went to and the errors.
     */
    private function SendPush(string $title, string $text, ?array $targets = null): array
    {
        $title = mb_substr(trim($title), 0, self::PUSH_TITLE_MAX);
        $text = mb_substr(trim($text), 0, self::PUSH_TEXT_MAX);
        $result = ['sent' => [], 'errors' => []];
        $targets = $this->PushTargets($targets);
        if ($targets === []) {
            $result['errors'][] = $this->Translate('No target is set (panel "Messages").');
            return $result;
        }
        foreach ($targets as $id) {
            $name = IPS_GetName($id);
            $kind = $this->TargetKind($id);
            $function = ['webfront' => 'WFC_PushNotification', 'pushover' => 'TUPO_SendMessage', 'tile' => 'VISU_PostNotification'][$kind] ?? '';
            if ($function === '') {
                $result['errors'][] = sprintf($this->Translate('"%s" is not a tile visualization, WebFront or Pushover instance.'), $name);
                continue;
            }
            $ok = false;
            if (function_exists($function)) {
                try {
                    switch ($kind) {
                        case 'webfront':
                            $ok = WFC_PushNotification($id, $title, $text, '', 0);
                            break;
                        case 'pushover':
                            $ok = TUPO_SendMessage($id, $title, $text, 0);
                            break;
                        default:
                            $ok = VISU_PostNotification($id, $title, $text, 'Info', 0);
                    }
                } catch (Throwable $e) {
                    $ok = false;
                    $this->SendDebug('Push ' . $name, $e->getMessage(), 0);
                }
            }
            if ($ok === false) {
                $result['errors'][] = sprintf($this->Translate('Push to "%s" failed.'), $name);
            } else {
                $result['sent'][] = $name;
            }
        }
        return $result;
    }

    /** Button "Send test push" – with the targets as they are in the form (also before "Apply changes"). */
    private function TargetTest(string $selection): void
    {
        $ids = json_decode($selection, true);
        $result = $this->SendPush('Faikout Test', sprintf($this->Translate('Test message of "%s" – push messages arrive.'), IPS_GetName($this->InstanceID)),
            is_array($ids) ? array_map('intval', $ids) : null);
        $this->UpdateFormField('PushResult', 'caption', $this->PushResultText($result));
    }

    protected function DeliverPush(string $title, string $text): array
    {
        return $this->SendPush($title, $text);
    }

    /** Values of the placeholders for preview and test: from the current state, else an example. */
    protected function PushValues(string $name): array
    {
        $fill = ['{Name}' => IPS_GetName($this->InstanceID)];
        switch ($name) {
            case 'Unreachable':
                $problem = $this->ReachabilityProblem();
                return $fill + ['{Grund}' => $this->ReasonText($problem !== '' ? $problem : 'offline'), '{Seit}' => date('H:i')];
            case 'Error':
                $id = @$this->GetIDForIdent('error_description');
                $last = $id !== false ? trim((string) GetValue($id)) : '';
                return $fill + ['{Fehler}' => $last !== '' ? $last : 'U4: ' . $this->Translate('example of an error text')];
            default:
                return $fill + ['{Meldung}' => sprintf($this->Translate('%s: not accepted – %s'), $this->Translate('Target temperature'), $this->Translate('the air conditioner refused the change'))];
        }
    }

    private function Hostname(): string
    {
        return trim($this->ReadPropertyString('Hostname'));
    }

    private function DeviceID(): string
    {
        $id = $this->ReadAttributeString('state_id');
        return preg_match('/^[0-9A-Fa-f]{12}$/', $id) ? strtoupper($id) : '';
    }

    private function SetStatusIfChanged(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
