<?php

namespace App\Libraries;

/**
 * Dumps the default MySQL database with mysqldump and uploads it to Dropbox.
 *
 * Configuration (.env):
 *   DROPBOX_CLIENT_ID, DROPBOX_CLIENT_SECRET, DROPBOX_REFRESH_TOKEN  (required)
 *   DROPBOX_BACKUP_FOLDER  (optional, default "/evergreen_database")
 *   MYSQLDUMP_PATH         (optional, default "mysqldump" from PATH)
 */
class DatabaseBackupService
{
    /**
     * @return array{success: bool, message: string, path: ?string}
     */
    public function run(): array
    {
        $clientId     = (string) env('DROPBOX_CLIENT_ID', '');
        $clientSecret = (string) env('DROPBOX_CLIENT_SECRET', '');
        $refreshToken = (string) env('DROPBOX_REFRESH_TOKEN', '');

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            return $this->fail('Dropbox credentials are missing. Set DROPBOX_CLIENT_ID, DROPBOX_CLIENT_SECRET and DROPBOX_REFRESH_TOKEN in .env.');
        }

        $dir = WRITEPATH . 'database';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return $this->fail('Could not create backup directory: ' . $dir);
        }

        $dumpFile = $dir . DIRECTORY_SEPARATOR . date('Y-m-d_H-i-s') . '.sql';

        try {
            $dumpError = $this->dump($dumpFile);
            if ($dumpError !== null) {
                return $this->fail('mysqldump failed: ' . $dumpError);
            }

            $token = $this->getAccessToken($clientId, $clientSecret, $refreshToken);
            if ($token === null) {
                return $this->fail('Failed to obtain Dropbox access token.');
            }

            $folder      = '/' . trim((string) env('DROPBOX_BACKUP_FOLDER', '/evergreen_database'), '/');
            $dropboxPath = $folder . '/' . basename($dumpFile);

            $uploadError = $this->upload($token, $dumpFile, $dropboxPath);
            if ($uploadError !== null) {
                return $this->fail('Dropbox upload failed: ' . $uploadError);
            }

            return ['success' => true, 'message' => 'Backup uploaded to Dropbox as ' . $dropboxPath, 'path' => $dropboxPath];
        } finally {
            if (is_file($dumpFile)) {
                unlink($dumpFile);
            }
        }
    }

    /**
     * Returns null on success, or an error message.
     */
    private function dump(string $dumpFile): ?string
    {
        $db = config('Database')->default;

        $command = [
            (string) env('MYSQLDUMP_PATH', 'mysqldump'),
            '--host=' . $db['hostname'],
            '--port=' . ($db['port'] ?: 3306),
            '--user=' . $db['username'],
            '--single-transaction',
            '--routines',
            '--triggers',
            $db['database'],
        ];

        // Password goes via MYSQL_PWD so it isn't on the command line (and no warning is printed).
        $environment = getenv();
        $environment['MYSQL_PWD'] = (string) $db['password'];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $dumpFile, 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, null, $environment);
        if (!is_resource($process)) {
            return 'could not start mysqldump. Is it installed, or is MYSQLDUMP_PATH set?';
        }

        fclose($pipes[0]);
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            return $stderr !== '' ? $stderr : 'exit code ' . $exitCode;
        }

        clearstatcache(true, $dumpFile);
        if (!is_file($dumpFile) || filesize($dumpFile) === 0) {
            return 'dump file is empty.';
        }

        return null;
    }

    private function getAccessToken(string $clientId, string $clientSecret, string $refreshToken): ?string
    {
        $ch = curl_init('https://api.dropboxapi.com/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POSTFIELDS     => http_build_query([
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id'     => $clientId,
                'client_secret' => $clientSecret,
            ]),
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        $data = is_string($response) ? json_decode($response, true) : null;

        return is_array($data) && !empty($data['access_token']) ? (string) $data['access_token'] : null;
    }

    /**
     * Returns null on success, or an error message.
     */
    private function upload(string $accessToken, string $file, string $dropboxPath): ?string
    {
        $ch = curl_init('https://content.dropboxapi.com/2/files/upload');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/octet-stream',
                'Dropbox-API-Arg: ' . json_encode([
                    'path'       => $dropboxPath,
                    'mode'       => 'overwrite',
                    'autorename' => false,
                    'mute'       => true,
                ]),
            ],
            CURLOPT_POSTFIELDS     => file_get_contents($file),
        ]);

        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError !== '') {
            return $curlError;
        }

        if ($httpCode !== 200) {
            $result = is_string($response) ? json_decode($response, true) : null;
            return $result['error_summary'] ?? ('HTTP ' . $httpCode);
        }

        return null;
    }

    private function fail(string $message): array
    {
        log_message('error', 'Database backup: ' . $message);

        return ['success' => false, 'message' => $message, 'path' => null];
    }
}
