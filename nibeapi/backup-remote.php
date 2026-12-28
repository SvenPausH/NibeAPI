<?php
/**
 * Datensicherung: Kopie auf einen Server mit SSH (SFTP)
 * backup-remote.php
 *
 * Benutzt die cURL-Erweiterung, die NibeAPI ohnehin braucht. cURL muss SFTP können (Docker-Image und
 * Debian/Ubuntu: ja).
 */

/** Der Schlüssel des Servers ist noch nicht bestätigt oder hat sich geändert */
class NibeHostKeyException extends Exception {
    public string $fingerprint = '';
}

class NibeBackupRemote {
    private array $s;
    private string $sshKey;

    public static function available(): bool {
        return function_exists('curl_version') && in_array('sftp', curl_version()['protocols'], true);
    }

    public function __construct(array $cfg) {
        if (!self::available()) {
            throw new Exception('Die cURL-Erweiterung von PHP kann auf diesem System kein SFTP.');
        }
        if ($cfg['server']['host'] === '') {
            throw new Exception('Es ist kein Sicherungsserver eingerichtet.');
        }
        $this->s = $cfg['server'];
        $this->sshKey = $cfg['ssh_key'];
    }

    /** Neues Schlüsselpaar für die Anmeldung am Server */
    public static function newKey(): string {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if (!$key || !openssl_pkey_export($key, $pem)) {
            throw new Exception('Der SSH-Schlüssel konnte nicht erzeugt werden.');
        }
        return $pem;
    }

    /** Zeile für ~/.ssh/authorized_keys auf dem Server */
    public static function publicKeyLine(string $pem): string {
        $key = $pem !== '' ? openssl_pkey_get_private($pem) : false;
        if (!$key) {
            return '';
        }
        $ec = openssl_pkey_get_details($key)['ec'];
        $point = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $blob = '';
        foreach (['ecdsa-sha2-nistp256', 'nistp256', $point] as $part) {
            $blob .= pack('N', strlen($part)) . $part;
        }
        return 'ecdsa-sha2-nistp256 ' . base64_encode($blob) . ' nibeapi';
    }

    /** Pfad auf dem Server: relativ zum Home-Verzeichnis oder absolut mit führendem / */
    private function path(string $name = ''): string {
        $p = $this->s['path'];
        $p = substr($p, 0, 1) === '/' ? rtrim($p, '/') : '/~/' . trim(preg_replace('#^~/?#', '', $p), '/');
        return rtrim($p, '/') . '/' . $name;
    }

    private function url(string $name = ''): string {
        $path = implode('/', array_map(fn($p) => $p === '~' ? '~' : rawurlencode($p), explode('/', $this->path($name))));
        $host = strpos($this->s['host'], ':') !== false ? '[' . $this->s['host'] . ']' : $this->s['host'];
        return 'sftp://' . $host . $path;
    }

    private function run(array $options, bool $probe = false): string {
        $keyFile = null;
        $ch = curl_init();
        try {
            $opt = [
                CURLOPT_PORT => (int)$this->s['port'],
                CURLOPT_PROTOCOLS => CURLPROTO_SFTP,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_LOW_SPEED_LIMIT => 1,
                CURLOPT_LOW_SPEED_TIME => 60,
                CURLOPT_PROXY => '',
                // Wird vor der Anmeldung geprüft. Ohne bestätigten Schlüssel steht hier absichtlich ein falscher Wert,
                // damit nie ein Passwort an einen unbekannten Server geht.
                CURLOPT_SSH_HOST_PUBLIC_KEY_MD5 => $probe || $this->s['hostkey'] === ''
                    ? str_repeat('0', 32) : str_replace(':', '', $this->s['hostkey']),
                CURLOPT_USERNAME => $this->s['user'],
            ];
            if ($this->s['auth'] === 'password') {
                $opt[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD | CURLSSH_AUTH_KEYBOARD;
                $opt[CURLOPT_PASSWORD] = $this->s['password'];
            } else {
                $keyFile = nibeBackupTemp();
                $old = umask(0077);
                file_put_contents($keyFile, $this->sshKey);
                file_put_contents($keyFile . '-pub', self::publicKeyLine($this->sshKey) . "\n");
                umask($old);
                $opt[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PUBLICKEY;
                $opt[CURLOPT_SSH_PRIVATE_KEYFILE] = $keyFile;
                $opt[CURLOPT_SSH_PUBLIC_KEYFILE] = $keyFile . '-pub';
            }
            foreach ($options + $opt as $k => $v) {
                if (!curl_setopt($ch, $k, $v)) {
                    throw new Exception('Die SFTP-Einstellungen werden von cURL nicht unterstützt.');
                }
            }
            $result = curl_exec($ch);
            $no = curl_errno($ch);
            $msg = curl_error($ch) ?: (string)curl_strerror($no);
        } finally {
            curl_close($ch);
            if ($keyFile !== null) {
                @unlink($keyFile);
                @unlink($keyFile . '-pub');
            }
        }
        if ($no === 0) {
            return is_string($result) ? $result : '';
        }
        if ($no === 60 || $no === 51) { // CURLE_PEER_FAILED_VERIFICATION
            $e = new NibeHostKeyException($this->s['hostkey'] === ''
                ? 'Der Schlüssel des Servers ist noch nicht bestätigt. Bitte unter „Sicherungsserver“ die Verbindung testen.'
                : 'Der Schlüssel des Servers hat sich geändert. Bitte unter „Sicherungsserver“ prüfen und bestätigen.');
            if (preg_match('/Remote ([0-9a-f]{32}) is not equal/i', $msg, $m)) {
                $e->fingerprint = implode(':', str_split(strtolower($m[1]), 2));
            }
            throw $e;
        }
        if ($no === 67) {
            throw new Exception('Anmeldung am Server abgelehnt. Bitte Benutzer und Schlüssel oder Passwort prüfen.');
        }
        if (in_array($no, [6, 7, 28], true)) {
            throw new Exception('Der Sicherungsserver ist nicht erreichbar: ' . $msg);
        }
        throw new Exception('Sicherungsserver: ' . $msg, $no);
    }

    /** Fingerabdruck des Servers holen, ohne sich anzumelden */
    public function fingerprint(): string {
        try {
            $this->run([CURLOPT_URL => $this->url(), CURLOPT_NOBODY => true], true);
        } catch (NibeHostKeyException $e) {
            if ($e->fingerprint !== '') {
                return $e->fingerprint;
            }
        }
        throw new Exception('Der Fingerabdruck des Servers konnte nicht gelesen werden.');
    }

    private function quote(string $name): string {
        // In Befehlen kennt cURL die Schreibweise /~/ nicht. Relative Pfade gelten dort ab dem Home-Verzeichnis.
        return '"' . addcslashes(preg_replace('#^/~/#', '', $this->path($name)), '"\\') . '"';
    }

    public function list(): array {
        try {
            $out = $this->run([CURLOPT_URL => $this->url()]);
        } catch (NibeHostKeyException $e) {
            throw $e;
        } catch (Exception $e) {
            if (in_array($e->getCode(), [9, 78], true)) { // Verzeichnis gibt es noch nicht
                return [];
            }
            throw $e;
        }
        $files = [];
        foreach (preg_split('/\R/', $out) as $line) {
            if (preg_match('/^-\S+\s+\S+\s+\S+\s+\S+\s+(\d+)\s.*\s(\S+)$/', $line, $m) && ($f = nibeBackupParseName($m[2]))) {
                $f['size'] = (int)$m[1];
                $files[] = $f;
            }
        }
        return nibeBackupSort($files);
    }

    /** Überträgt unter einem vorläufigen Namen, damit eine abgebrochene Übertragung nie wie eine Sicherung aussieht */
    public function put(string $file, string $name): void {
        $fh = fopen($file, 'rb');
        try {
            $this->run([
                CURLOPT_URL => $this->url($name . '.part'),
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => filesize($file),
                CURLOPT_FTP_CREATE_MISSING_DIRS => true,
                CURLOPT_NEW_FILE_PERMS => 0600,
            ]);
        } finally {
            if (is_resource($fh)) {
                fclose($fh);
            }
        }
        $this->run([CURLOPT_URL => $this->url(), CURLOPT_NOBODY => true, CURLOPT_QUOTE => [
            '*rm ' . $this->quote($name), // * = Fehler ignorieren, falls es die Datei noch nicht gibt
            'rename ' . $this->quote($name . '.part') . ' ' . $this->quote($name),
        ]]);
        if (nibeBackupParseName($name)) {
            foreach ($this->list() as $f) {
                if ($f['name'] === $name && $f['size'] === filesize($file)) {
                    return;
                }
            }
            throw new Exception('Die Sicherung ist nicht vollständig auf dem Server angekommen.');
        }
    }

    public function get(string $name, string $dst): void {
        $fh = fopen($dst, 'wb');
        try {
            $this->run([CURLOPT_URL => $this->url($name), CURLOPT_RETURNTRANSFER => false, CURLOPT_FILE => $fh]);
        } finally {
            fclose($fh);
        }
    }

    public function delete(string $name): void {
        $this->run([CURLOPT_URL => $this->url(), CURLOPT_NOBODY => true, CURLOPT_QUOTE => ['rm ' . $this->quote($name)]]);
    }

    /** Darf in das Verzeichnis geschrieben werden? */
    public function test(): int {
        $tmp = nibeBackupTemp();
        file_put_contents($tmp, 'test');
        $name = '.nibeapi-test-' . bin2hex(random_bytes(4));
        try {
            $this->put($tmp, $name);
            $this->delete($name);
        } finally {
            @unlink($tmp);
        }
        return count($this->list());
    }
}
