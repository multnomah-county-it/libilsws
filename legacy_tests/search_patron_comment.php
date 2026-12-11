<?php

declare(strict_types=1);

require_once 'vendor/autoload.php';

use Libilsws\Libilsws;

if ($argc < 2 || trim($argv[1]) === '') {
    fwrite(STDERR, "Usage: php {$argv[0]} <search_value> [config_path]\n");
    exit(1);
}

$search = trim($argv[1]);
$configPath = $argv[2] ?? './libilsws.yaml';

if (strlen($search) > 40) {
    fwrite(STDERR, "Error: searchPatron() limits search values to 40 characters.\n");
    exit(1);
}

try {
    $ilsws = new Libilsws($configPath);
    $token = $ilsws->connect();

    $pageSize = 100;
    $startRow = 1;
    $totalResults = null;
    $matches = [];

    do {
        $params = [
            'ct' => (string) $pageSize,
            'rw' => (string) $startRow,
            'j' => 'AND',
            'includeFields' => 'key,barcode,firstName,lastName,customInformation{*}',
        ];

        $response = $ilsws->searchPatron($token, 'COMMENT', $search, $params);

        if ($totalResults === null) {
            $totalResults = (int) ($response['totalResults'] ?? 0);
        }

        if (empty($response['result']) || !is_array($response['result'])) {
            break;
        }

        foreach ($response['result'] as $record) {
            // Symphony may return null placeholders for deleted records
            if (!is_array($record) || empty($record['key'])) {
                continue;
            }

            $fields = $record['fields'] ?? [];
            $comments = [];

            foreach ($fields['customInformation'] ?? [] as $info) {
                if (($info['fields']['code']['key'] ?? '') === 'COMMENT') {
                    $comments[] = $info['fields']['data'] ?? '';
                }
            }

            $matches[] = [
                'key' => $record['key'],
                'barcode' => $fields['barcode'] ?? '',
                'name' => trim(($fields['firstName'] ?? '') . ' ' . ($fields['lastName'] ?? '')),
                'comments' => $comments,
            ];
        }

        $startRow += $pageSize;
    } while ($startRow <= $totalResults);

    if (empty($matches)) {
        echo "No patrons found matching COMMENT:{$search}\n";
        exit(0);
    }

    echo "Found " . count($matches) . " patron(s) (totalResults: {$totalResults}):\n\n";

    foreach ($matches as $patron) {
        echo "Patron Key: {$patron['key']}\n";
        echo "Barcode:    {$patron['barcode']}\n";
        echo "Name:       {$patron['name']}\n";
        foreach ($patron['comments'] as $comment) {
            echo "COMMENT:    {$comment}\n";
        }
        echo str_repeat('-', 40) . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Error: {$e->getMessage()}\n");
    exit(1);
}
