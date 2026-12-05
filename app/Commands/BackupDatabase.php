<?php

namespace App\Commands;

use App\Libraries\DatabaseBackupService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class BackupDatabase extends BaseCommand
{
    protected $group       = 'App';
    protected $name        = 'task:backup-database';
    protected $description = 'Exports the MySQL database via mysqldump and uploads it to Dropbox.';
    // /usr/local/bin/ea-php81 /home/myperson/public_html/evergreen/spark task:backup-database

    public function run(array $params)
    {
        CLI::write('Running database backup...');

        $result = (new DatabaseBackupService())->run();

        if (!$result['success']) {
            CLI::error($result['message']);
            return EXIT_ERROR;
        }

        CLI::write($result['message'], 'green');
        return EXIT_SUCCESS;
    }
}
