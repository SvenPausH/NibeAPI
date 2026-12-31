<?php
/**
 * MQTT: Datenpunkte auswählen
 * mqtt.php
 *
 * Zeigt alle Datenpunkte mit aktuellem Wert und legt fest, welche per MQTT gesendet werden.
 * Gesendet wird von notification-monitor.php.
 */

header('Content-Type: text/html; charset=utf-8');
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/selections.php';
require_once __DIR__ . '/mqtt-lib.php';

if (!USE_DB || !empty(nibeSettingsState()['error'])) {
    header('Location: einstellungen.php');
    exit;
}

nibeAuthStartSession();
if (empty($_SESSION['nibe_csrf'])) {
    $_SESSION['nibe_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['nibe_csrf'];
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$error = null;
$devices = [];
$points = [];
$selected = [];
$presets = [];
$state = null;
$deviceId = 0;
try {
    $devices = getAllDevices();
    $ids = array_map(fn($d) => (int)$d['deviceId'], $devices);
    $deviceId = (int)($_REQUEST['deviceId'] ?? ($ids[0] ?? 0));
    if (!in_array($deviceId, $ids, true)) {
        throw new Exception('Das Gerät ist noch nicht gespeichert. Bitte zuerst die Übersicht öffnen.');
    }
    $raw = json_decode(fetchApiData(API_BASE_URL . '/api/' . API_VERSION . '/devices/' . $deviceId . '/points',
        API_KEY, API_USERNAME, API_PASSWORD), true);
    if (!is_array($raw)) {
        throw new Exception('Ungültige Antwort der Wärmepumpe.');
    }
    $points = processApiData($raw, $deviceId);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $new = json_decode((string)($_POST['ids'] ?? ''), true);
        if (!isset($_POST['csrf']) || !hash_equals($csrf, (string)$_POST['csrf'])) {
            $error = 'Sitzung abgelaufen – bitte Seite neu laden und erneut speichern.';
        } elseif (!is_array($new)) {
            $error = 'Ungültige Auswahl, es wurde nichts gespeichert.';
        } else {
            $known = array_map(fn($p) => (int)$p['variableid'], $points);
            nibeMqttSaveSelection($deviceId, array_intersect(array_map('intval', $new), $known), $points);
            header('Location: mqtt.php?saved=1&deviceId=' . $deviceId);
            exit;
        }
    }
    $selected = array_fill_keys(nibeMqttSelectedIds($deviceId, $points), true);
    foreach (getSelections($deviceId) as $s) {
        $presets[] = ['name' => $s['name'], 'ids' => getSelection($s['id'])['apiIds'] ?? []];
    }
    $state = nibeMqttState();
} catch (Throwable $ex) {
    $error = $ex->getMessage();
}

$kind = function (array $p): string {
    if (nibeMqttIsCounter($p)) {
        return 'Zähler';
    }
    $names = ['temperature' => 'Temperatur', 'power' => 'Leistung', 'energy' => 'Energie, kein Zähler', 'frequency' => 'Frequenz',
              'current' => 'Strom', 'voltage' => 'Spannung', 'pressure' => 'Druck', 'duration' => 'Dauer', 'volume_flow_rate' => 'Durchfluss'];
    return $names[nibeMqttDescribe($p)['device_class'] ?? ''] ?? 'Messwert';
};
// Gewählte zuerst, sonst nach API-ID
usort($points, fn($a, $b) => [!isset($selected[(int)$a['variableid']]), (int)$a['variableid']]
    <=> [!isset($selected[(int)$b['variableid']]), (int)$b['variableid']]);
$json = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$eedcOn = preg_match(NIBE_EEDC_TOPIC, (string)MQTT_EEDC_TOPIC) === 1;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nibe MQTT <?php echo $e(NIBEAPI_VERSION); ?></title>
    <link rel="stylesheet" href="assets/styles.css?v=<?php echo @filemtime(__DIR__ . '/assets/styles.css'); ?>">
    <link rel="stylesheet" href="assets/einstellungen.css?v=<?php echo @filemtime(__DIR__ . '/assets/einstellungen.css'); ?>">
</head>
<body>
<div class="container set-container">
    <div class="header-actions set-header">
        <h1>📡 MQTT-Datenpunkte</h1>
        <div class="set-header-buttons">
            <?php echo nibeAuthLogoutButton(); ?>
            <button type="button" class="btn-reset" onclick="window.location.href='einstellungen.php#g_mqtt'">← Zurück zu den Einstellungen</button>
        </div>
    </div>

    <?php if (isset($_GET['saved'])): ?>
        <div class="set-msg set-ok">✔ Auswahl gespeichert. Sie gilt ab dem nächsten Durchlauf des Cronjobs (spätestens in einer Minute). Abgewählte Datenpunkte werden dabei aus Home Assistant entfernt.</div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="set-msg set-err">⚠ <?php echo $e($error); ?></div>
    <?php endif; ?>

    <?php if (!MQTT_ENABLED): ?>
        <div class="set-msg set-info">ℹ️ MQTT ist ausgeschaltet. Die Auswahl kann trotzdem schon gespeichert werden. Einschalten unter <a href="einstellungen.php#g_mqtt">Einstellungen → MQTT</a>.</div>
    <?php elseif (NOTIFICATIONS_CHECK_BY !== 'CRON'): ?>
        <div class="set-msg set-warn">⚠ Gesendet wird nur vom Cronjob. Bitte unter Einstellungen → Alarme „Alarme prüfen durch“ auf „Cronjob“ stellen.</div>
    <?php elseif ($state && $state['error'] !== ''): ?>
        <div class="set-msg set-err">⚠ Letzter Versuch am <?php echo $e(date('d.m.Y H:i', (int)$state['error_at'])); ?> fehlgeschlagen: <?php echo $e($state['error']); ?>
            <?php if ($state['ok']): ?><br><small>Zuletzt erfolgreich am <?php echo $e(date('d.m.Y H:i', (int)$state['ok'])); ?>.</small><?php endif; ?></div>
    <?php elseif ($state && $state['ok']): ?>
        <div class="set-msg set-ok">✔ Zuletzt gesendet am <?php echo $e(date('d.m.Y \u\m H:i:s', (int)$state['ok'])); ?> an <?php echo $e($state['broker']); ?>.</div>
    <?php else: ?>
        <div class="set-msg set-info">ℹ️ Es wurde noch nichts gesendet. Das übernimmt der Cronjob <code>notification-monitor.php</code>.</div>
    <?php endif; ?>

    <?php if ($points): ?>
    <form method="post" action="mqtt.php" id="mqttForm">
        <input type="hidden" name="csrf" value="<?php echo $e($csrf); ?>">
        <input type="hidden" name="deviceId" value="<?php echo $deviceId; ?>">
        <input type="hidden" name="ids" id="ids" value="">

        <div class="mqtt-tools">
            <?php if (count($devices) > 1): ?>
            <select onchange="window.location.href='mqtt.php?deviceId='+this.value" aria-label="Gerät">
                <?php foreach ($devices as $d): ?>
                <option value="<?php echo (int)$d['deviceId']; ?>"<?php echo (int)$d['deviceId'] === $deviceId ? ' selected' : ''; ?>><?php echo $e($d['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <input type="search" id="q" placeholder="Suchen: Bezeichnung, API-ID, Einheit …" aria-label="Suchen">
            <label class="mqtt-only"><input type="checkbox" id="only"> nur gewählte</label>
            <select id="preset" aria-label="Auswahl übernehmen">
                <option value="">Auswahl übernehmen …</option>
                <option value="default">Standard-Auswahl</option>
                <?php foreach ($presets as $i => $s): ?><option value="<?php echo $i; ?>"><?php echo $e($s['name']); ?></option><?php endforeach; ?>
            </select>
        </div>

        <div class="mqtt-table">
        <table>
            <thead><tr><th></th><th>Datenpunkt</th><th>API-ID</th><th>Wert</th><th>Art</th></tr></thead>
            <tbody>
            <?php foreach ($points as $p):
                $id = (int)$p['variableid'];
                $value = nibeMqttValue($p);
                $eedc = NIBE_MQTT_EEDC[$id] ?? null; ?>
            <tr>
                <td><input type="checkbox" id="p<?php echo $id; ?>" value="<?php echo $id; ?>"<?php echo isset($selected[$id]) ? ' checked' : ''; ?>></td>
                <td><label for="p<?php echo $id; ?>"><?php echo $e(nibeMqttTitle($p)); ?></label><?php
                    if ($eedcOn && $eedc): ?> <span class="set-badge">EEDC: <?php echo $e($eedc[1]); ?></span><?php endif; ?></td>
                <td><?php echo $id; ?></td>
                <td class="mqtt-value"><?php echo $value === null
                    ? '<span class="mqtt-none" title="Es wird nichts gesendet, solange kein gültiger Wert vorliegt">kein gültiger Wert</span>'
                    : $e(str_replace('.', ',', $value) . ' ' . $p['unit']); ?></td>
                <td><?php echo $e($kind($p)); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <div class="set-actions">
            <button type="submit" class="set-btn-save">💾 Speichern</button>
            <span id="count" class="mqtt-count"></span>
        </div>
    </form>
    <?php endif; ?>
</div>

<?php if ($points): ?>
<script>
(function () {
    var presets = <?php echo $json($presets); ?>;
    var defaults = <?php echo $json(nibeMqttDefaultIds($points)); ?>;
    var rows = Array.prototype.map.call(document.querySelectorAll('.mqtt-table tbody tr'), function (tr) {
        return { tr: tr, cb: tr.querySelector('input'), text: tr.textContent.toLowerCase() };
    });
    var q = document.getElementById('q'), only = document.getElementById('only'), preset = document.getElementById('preset');
    var chosen = function () { return rows.filter(function (r) { return r.cb.checked; }).map(function (r) { return +r.cb.value; }); };
    function count() { document.getElementById('count').textContent = chosen().length + ' von ' + rows.length + ' gewählt'; }
    function filter() {
        var words = q.value.toLowerCase().split(/\s+/).filter(Boolean);
        rows.forEach(function (r) {
            r.tr.hidden = (only.checked && !r.cb.checked) || !words.every(function (w) { return r.text.indexOf(w) >= 0; });
        });
    }
    q.addEventListener('input', filter);
    q.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); } });
    only.addEventListener('change', filter);
    document.querySelector('.mqtt-table').addEventListener('change', count);
    preset.addEventListener('change', function () {
        if (preset.value === '') { return; }
        var ids = preset.value === 'default' ? defaults : presets[preset.value].ids;
        rows.forEach(function (r) { r.cb.checked = ids.indexOf(+r.cb.value) >= 0; });
        preset.value = '';
        count(); filter();
    });
    // Als eine Liste senden: PHP nimmt höchstens 1000 einzelne Formularfelder an
    document.getElementById('mqttForm').addEventListener('submit', function () {
        document.getElementById('ids').value = JSON.stringify(chosen());
    });
    count();
})();
</script>
<?php endif; ?>
</body>
</html>
