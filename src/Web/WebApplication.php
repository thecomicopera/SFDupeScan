<?php

declare(strict_types=1);

namespace SfDupeScan\Web;

use JsonException;
use RuntimeException;
use SfDupeScan\Config\ProfileRepository;
use SfDupeScan\Config\ScanConfig;
use SfDupeScan\Csv\ColumnDetector;
use SfDupeScan\Csv\CsvStreamReader;
use SfDupeScan\Domain\FieldRole;
use SfDupeScan\Domain\SalesforceObjectType;
use SfDupeScan\Engine\ScannerEngine;
use SfDupeScan\Export\CsvReportExporter;
use SfDupeScan\Export\JsonReportExporter;

/**
 * Lightweight, zero-dependency HTTP front controller for SFDupeScan's browser UI and JSON/streaming endpoints.
 */
final readonly class WebApplication
{
    private ProfileRepository $profileRepo;
    private CsvStreamReader $csvReader;
    private ColumnDetector $columnDetector;
    private ScannerEngine $scannerEngine;
    private CsvReportExporter $csvExporter;
    private JsonReportExporter $jsonExporter;
    private string $fixturesDir;
    private string $tmpDir;
    private string $templatesDir;

    public function __construct(string $projectRoot)
    {
        $this->profileRepo = new ProfileRepository($projectRoot . DIRECTORY_SEPARATOR . 'profiles');
        $this->csvReader = new CsvStreamReader();
        $this->columnDetector = new ColumnDetector();
        $this->scannerEngine = new ScannerEngine();
        $this->csvExporter = new CsvReportExporter();
        $this->jsonExporter = new JsonReportExporter();
        $this->fixturesDir = $projectRoot . DIRECTORY_SEPARATOR . 'fixtures';
        $this->tmpDir = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp';
        $this->templatesDir = $projectRoot . DIRECTORY_SEPARATOR . 'templates';
    }

    public function handleRequest(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($rawUri, PHP_URL_PATH);
        $path = is_string($path) ? rtrim($path, '/') : '';
        if ($path === '') {
            $path = '/';
        }

        // Security headers
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');

        try {
            if ($method === 'GET' && $path === '/') {
                $this->renderIndexPage();

                return;
            }

            if ($method === 'GET' && $path === '/api/profiles') {
                $this->jsonResponse(['profiles' => $this->profileRepo->listProfiles()]);

                return;
            }

            if ($method === 'POST' && $path === '/api/profiles') {
                $this->verifyCsrf();
                $this->handleSaveProfile();

                return;
            }

            if ($method === 'POST' && $path === '/api/profiles/delete') {
                $this->verifyCsrf();
                $this->handleDeleteProfile();

                return;
            }

            if ($method === 'POST' && $path === '/api/inspect') {
                $this->verifyCsrf();
                $this->handleInspectCsv();

                return;
            }

            if ($method === 'POST' && $path === '/api/scan') {
                $this->verifyCsrf();
                $this->handleScanCsv();

                return;
            }

            if ($method === 'GET' && str_starts_with($path, '/api/export/')) {
                $token = substr($path, strlen('/api/export/'));
                $this->handleExport($token);

                return;
            }

            $this->jsonResponse(['error' => 'Not found.'], 404);
        } catch (\Throwable $e) {
            $status = $e instanceof \InvalidArgumentException ? 400 : 500;
            $this->jsonResponse(['error' => $e->getMessage()], $status);
        }
    }

    private function renderIndexPage(): void
    {
        header('Content-Type: text/html; charset=UTF-8');

        $csrfToken = (string) $_SESSION['csrf_token'];
        $profiles = $this->profileRepo->listProfiles();
        $fixtures = $this->listSampleFixtures();
        $fieldRoles = array_map(
            static fn (FieldRole $r): array => ['value' => $r->value, 'label' => $r->label()],
            FieldRole::cases(),
        );

        require $this->templatesDir . DIRECTORY_SEPARATOR . 'layout.php';
    }

    private function handleSaveProfile(): void
    {
        $payload = $this->readJsonBody();
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Profile name is required.');
        }

        $slugInput = trim((string) ($payload['slug'] ?? $name));
        $config = ScanConfig::fromArray($payload);
        $savedSlug = $this->profileRepo->save($slugInput, $config);

        $this->jsonResponse([
            'slug' => $savedSlug,
            'profiles' => $this->profileRepo->listProfiles(),
        ], 201);
    }

    private function handleDeleteProfile(): void
    {
        $payload = $this->readJsonBody();
        $slug = trim((string) ($payload['slug'] ?? ''));
        if ($slug === '') {
            throw new \InvalidArgumentException('Profile slug is required.');
        }

        $deleted = $this->profileRepo->delete($slug);
        $this->jsonResponse([
            'deleted' => $deleted,
            'profiles' => $this->profileRepo->listProfiles(),
        ]);
    }

    private function handleInspectCsv(): void
    {
        [$filePath, $sourceName] = $this->resolveCsvInput();
        $inspection = $this->csvReader->inspect($filePath, 6);
        $headers = $inspection['headers'];
        $detectedType = $this->columnDetector->detectObjectType($headers, $inspection['sample_rows']);
        $detectedMapping = $this->columnDetector->detectMapping($headers, $detectedType);

        $this->jsonResponse([
            'source_name' => $sourceName,
            'headers' => $headers,
            'detected_object_type' => $detectedType->value,
            'detected_object_label' => $detectedType->label(),
            'detected_mapping' => $detectedMapping->toArray(),
            'sample_rows' => $inspection['sample_rows'],
        ]);
    }

    private function handleScanCsv(): void
    {
        [$filePath, $sourceName] = $this->resolveCsvInput();

        $rawConfigJson = $_POST['config'] ?? '';
        $configData = [];
        if (is_string($rawConfigJson) && trim($rawConfigJson) !== '') {
            try {
                $decoded = json_decode($rawConfigJson, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    $configData = $decoded;
                }
            } catch (JsonException $e) {
                throw new \InvalidArgumentException('Invalid config JSON payload: ' . $e->getMessage(), 0, $e);
            }
        }

        $config = ScanConfig::fromArray($configData);
        $result = $this->scannerEngine->scanFile($filePath, $config, $sourceName);
        $exportToken = $this->persistExportSnapshot($result);

        $this->jsonResponse([
            'export_token' => $exportToken,
            'result' => $result->toArray(),
        ]);
    }

    private function handleExport(string $token): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new \InvalidArgumentException('Invalid export token.');
        }

        $snapshotPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'scan_' . $token . '.json';
        if (!is_file($snapshotPath)) {
            $this->jsonResponse(['error' => 'Report snapshot has expired. Please run the scan again.'], 404);

            return;
        }

        $format = strtolower((string) ($_GET['format'] ?? 'csv'));
        $section = strtolower((string) ($_GET['section'] ?? 'all'));
        if (!in_array($section, ['all', 'pairs', 'quality'], true)) {
            $section = 'all';
        }

        $rawJson = @file_get_contents($snapshotPath);
        if ($rawJson === false) {
            throw new RuntimeException('Failed to read cached scan report.');
        }

        $safeBase = 'sf-dupescan-report-' . substr($token, 0, 8);

        if ($format === 'json') {
            header('Content-Type: application/json; charset=UTF-8');
            header(sprintf('Content-Disposition: attachment; filename="%s.json"', $safeBase));
            echo $rawJson;

            return;
        }

        try {
            $decoded = json_decode($rawJson, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Corrupt report snapshot.', 0, $e);
        }

        $resultArray = is_array($decoded['result'] ?? null) ? $decoded['result'] : [];

        header('Content-Type: text/csv; charset=UTF-8');
        header(sprintf('Content-Disposition: attachment; filename="%s-%s.csv"', $safeBase, $section));

        $out = fopen('php://output', 'wb');
        if ($out === false) {
            throw new RuntimeException('Failed to open output stream.');
        }
        try {
            $this->csvExporter->writeArrayToStream($resultArray, $out, $section);
        } finally {
            fclose($out);
        }
    }

    /**
     * @return array{0: string, 1: string} [filePath, sourceName]
     */
    private function resolveCsvInput(): array
    {
        $sampleKey = trim((string) ($_POST['sample_fixture'] ?? ''));
        if ($sampleKey !== '') {
            $fixtures = $this->listSampleFixtures();
            foreach ($fixtures as $fixture) {
                if ($fixture['key'] === $sampleKey) {
                    return [$fixture['path'], $fixture['filename']];
                }
            }

            throw new \InvalidArgumentException('Selected sample fixture was not found.');
        }

        if (!isset($_FILES['csv_file']) || !is_array($_FILES['csv_file'])) {
            throw new \InvalidArgumentException('Please upload a CSV file or pick a sample dataset.');
        }

        $upload = $_FILES['csv_file'];
        $errorCode = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errorCode !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('CSV upload failed (error code ' . $errorCode . ').');
        }

        $tmpPath = (string) ($upload['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new \InvalidArgumentException('Uploaded CSV temporary file is missing.');
        }

        $originalName = basename((string) ($upload['name'] ?? 'upload.csv'));

        return [$tmpPath, $originalName];
    }

    /**
     * @return list<array{key: string, label: string, filename: string, path: string, description: string}>
     */
    private function listSampleFixtures(): array
    {
        $catalog = [
            'leads_sample' => [
                'label' => 'Sample Salesforce Leads (dupes, 15/18 IDs, custom fields, bad data)',
                'filename' => 'leads_sample.csv',
                'description' => 'Leads with UTF-8 BOM, multiline quotes, +tag emails, 15/18-char IDs, and Custom_External_ID__c.',
            ],
            'contacts_sample' => [
                'label' => 'Sample Salesforce Contacts (phone variants, typos, stale IDs)',
                'filename' => 'contacts_sample.csv',
                'description' => 'Contacts with formatting anomalies, name swaps, and CRM_Legacy_Key__c.',
            ],
            'accounts_sample' => [
                'label' => 'Sample Salesforce Accounts (Inc/LLC suffixes, domains, ARR proximity)',
                'filename' => 'accounts_sample.csv',
                'description' => 'B2B Accounts with legal suffixes, website domains, billing addresses, and Annual_ARR__c.',
            ],
        ];

        $available = [];
        foreach ($catalog as $key => $meta) {
            $fullPath = $this->fixturesDir . DIRECTORY_SEPARATOR . $meta['filename'];
            if (is_file($fullPath)) {
                $available[] = [
                    'key' => $key,
                    'label' => $meta['label'],
                    'filename' => $meta['filename'],
                    'path' => $fullPath,
                    'description' => $meta['description'],
                ];
            }
        }

        return $available;
    }

    private function persistExportSnapshot(\SfDupeScan\Domain\ScanResult $result): string
    {
        if (!is_dir($this->tmpDir) && !mkdir($this->tmpDir, 0775, true) && !is_dir($this->tmpDir)) {
            throw new RuntimeException('Failed to create temporary report storage directory.');
        }

        // Prune snapshots older than 2 hours
        $existing = glob($this->tmpDir . DIRECTORY_SEPARATOR . 'scan_*.json');
        if ($existing !== false) {
            $cutoff = time() - 7200;
            foreach ($existing as $file) {
                if (@filemtime($file) < $cutoff) {
                    @unlink($file);
                }
            }
        }

        $token = bin2hex(random_bytes(16));
        $targetPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'scan_' . $token . '.json';
        $this->jsonExporter->writeToFile($result, $targetPath, true);

        return $token;
    }

    private function verifyCsrf(): void
    {
        $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
        $provided = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));

        if ($sessionToken === '' || $provided === '' || !hash_equals($sessionToken, $provided)) {
            throw new \InvalidArgumentException('Invalid or missing CSRF token. Reload the page and try again.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new \InvalidArgumentException('Invalid JSON request body: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('JSON request body must be an object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonResponse(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
