<?php

declare(strict_types=1);

/**
 * @var string $csrfToken
 * @var list<array<string, mixed>> $profiles
 * @var list<array{key: string, label: string, filename: string, path: string, description: string}> $fixtures
 * @var list<array{value: string, label: string}> $fieldRoles
 */

$esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$bootstrapJson = json_encode([
    'csrf_token' => $csrfToken,
    'profiles' => $profiles,
    'fixtures' => array_map(static fn (array $f): array => [
        'key' => $f['key'],
        'label' => $f['label'],
        'filename' => $f['filename'],
        'description' => $f['description'],
    ], $fixtures),
    'field_roles' => $fieldRoles,
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>SFDupeScan — Salesforce CSV Duplicate &amp; Data-Quality Scanner</title>
  <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
  <header class="site-header">
    <div class="container header-inner">
      <div class="brand">
        <span class="brand-mark" aria-hidden="true">SF</span>
        <div>
          <h1 class="brand-title">SFDupeScan</h1>
          <p class="brand-subtitle">Salesforce CSV Duplicate &amp; Data-Quality Scanner · PHP 8.2+</p>
        </div>
      </div>
      <div class="header-meta">
        <span class="pill pill-neutral">Streaming CSV</span>
        <span class="pill pill-info">Blocking Engine</span>
      </div>
    </div>
  </header>

  <main class="container main-grid">
    <!-- Left / Top Configuration Workspace -->
    <section class="card config-panel" aria-labelledby="config-heading">
      <div class="card-header">
        <h2 id="config-heading">1. Dataset &amp; Rule Configuration</h2>
        <p class="muted">Upload a Salesforce CSV export or load a sample fixture, tune weights &amp; custom rules, then run the scan.</p>
      </div>

      <div id="status-banner" class="status-banner" role="status" aria-live="polite" hidden></div>

      <form id="scan-form" method="POST" action="/api/scan" enctype="multipart/form-data" aria-labelledby="config-heading">
        <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">

        <!-- Saved Rule Profiles -->
        <fieldset class="fieldset-box">
          <legend>Saved Rule Profiles</legend>
          <div class="profile-row">
            <div class="field grow">
              <label for="profile-select">Load Saved Profile</label>
              <select id="profile-select" name="profile_slug">
                <option value="">— Custom / Unsaved —</option>
                <?php foreach ($profiles as $profile): ?>
                  <option value="<?= $esc((string) $profile['slug']) ?>">
                    <?= $esc((string) $profile['name']) ?> (<?= $esc((string) $profile['object_type']) ?>, <?= (int) $profile['custom_rule_count'] ?> custom)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="profile-actions">
              <button type="button" id="btn-save-profile" class="btn btn-secondary">Save Profile</button>
              <button type="button" id="btn-delete-profile" class="btn btn-ghost-danger" disabled>Delete</button>
            </div>
          </div>
          <div class="profile-meta-row">
            <div class="field grow">
              <label for="profile-name">Profile Name</label>
              <input type="text" id="profile-name" name="profile_name" value="Default Profile" autocomplete="off">
            </div>
            <div class="field grow">
              <label for="profile-desc">Description</label>
              <input type="text" id="profile-desc" name="profile_description" value="" placeholder="Optional team notes">
            </div>
          </div>
        </fieldset>

        <!-- CSV Source Selection -->
        <fieldset class="fieldset-box">
          <legend>CSV Source</legend>
          <div class="source-grid">
            <div class="field">
              <label for="csv-file">Upload Salesforce CSV File</label>
              <input type="file" id="csv-file" name="csv_file" accept=".csv,text/csv" aria-describedby="csv-file-hint">
              <span id="csv-file-hint" class="hint">Streams via fgetcsv (UTF-8 BOM, multiline quotes, 15/18-char Salesforce IDs).</span>
            </div>
            <div class="field">
              <label for="sample-fixture">Or Load Sample Fixture</label>
              <select id="sample-fixture" name="sample_fixture">
                <option value="">— None (use uploaded file) —</option>
                <?php foreach ($fixtures as $fixture): ?>
                  <option value="<?= $esc($fixture['key']) ?>"><?= $esc($fixture['label']) ?></option>
                <?php endforeach; ?>
              </select>
              <span class="hint">Instantly inspects headers &amp; maps columns for testing.</span>
            </div>
          </div>

          <div class="source-meta-bar" id="detected-meta" hidden>
            <span class="pill pill-info" id="detected-source-badge"></span>
            <span class="pill pill-neutral" id="detected-object-badge"></span>
            <span class="pill pill-neutral" id="detected-headers-badge"></span>
          </div>
        </fieldset>

        <!-- Object Type, Weights & Thresholds -->
        <fieldset class="fieldset-box">
          <legend>Scoring Weights &amp; Confidence Thresholds</legend>

          <div class="inline-grid-3">
            <div class="field">
              <label for="object-type">Salesforce Object Type</label>
              <select id="object-type" name="object_type">
                <option value="auto" selected>Auto-Detect</option>
                <option value="lead">Lead (00Q)</option>
                <option value="contact">Contact (003)</option>
                <option value="account">Account (001)</option>
                <option value="generic">Generic CSV</option>
              </select>
            </div>
            <div class="field">
              <label for="max-block-size">Max Blocking Bucket Size</label>
              <input type="number" id="max-block-size" name="max_block_size" min="2" max="5000" value="250" aria-describedby="block-hint">
              <span id="block-hint" class="hint">Skips generic super-blocks to avoid O(N²).</span>
            </div>
            <div class="field checkbox-field">
              <input type="checkbox" id="strip-plus-tag" name="strip_email_plus_tag" checked>
              <label for="strip-plus-tag">Strip email <code>+tag</code> sub-addressing</label>
            </div>
          </div>

          <div class="weights-grid">
            <div class="field">
              <label for="w-email">Email / Domain Weight</label>
              <input type="number" id="w-email" min="0" max="100" step="1" value="35">
            </div>
            <div class="field">
              <label for="w-name">Name / Company Weight</label>
              <input type="number" id="w-name" min="0" max="100" step="1" value="30">
            </div>
            <div class="field">
              <label for="w-phone">Phone Weight</label>
              <input type="number" id="w-phone" min="0" max="100" step="1" value="20">
            </div>
            <div class="field">
              <label for="w-address">Address Weight</label>
              <input type="number" id="w-address" min="0" max="100" step="1" value="15">
            </div>
            <div class="field">
              <label for="w-sfid">SF ID Match Bonus</label>
              <input type="number" id="w-sfid" min="0" max="100" step="1" value="40">
            </div>
          </div>

          <div class="thresholds-grid">
            <div class="field">
              <label for="t-high">High Confidence (&ge;)</label>
              <input type="number" id="t-high" min="0" max="100" step="1" value="80">
            </div>
            <div class="field">
              <label for="t-medium">Medium Confidence (&ge;)</label>
              <input type="number" id="t-medium" min="0" max="100" step="1" value="55">
            </div>
            <div class="field">
              <label for="t-low">Low Confidence (&ge;)</label>
              <input type="number" id="t-low" min="0" max="100" step="1" value="35">
            </div>
          </div>
        </fieldset>

        <!-- Manual Column Mapping (Collapsible Disclosure) -->
        <details class="disclosure-box" id="column-mapping-details">
          <summary>Manual Column Mapping <span class="muted">(auto-detected on CSV load; override any column)</span></summary>
          <div class="disclosure-body">
            <div id="column-mapping-grid" class="mapping-grid">
              <p class="muted">Select a CSV file or sample fixture to inspect headers and configure column mappings.</p>
            </div>
          </div>
        </details>

        <!-- Custom Field Scoring Rules -->
        <fieldset class="fieldset-box">
          <legend>Custom Field Scoring Rules (Salesforce <code>__c</code> or Any CSV Header)</legend>
          <p class="hint mb-sm">Match any custom column using Exact, Normalized Exact, Fuzzy, Numeric Proximity, or Contains—and boost or penalize the duplicate score.</p>

          <datalist id="csv-headers-datalist"></datalist>
          <div id="custom-rules-list" class="custom-rules-list"></div>

          <button type="button" id="btn-add-custom-rule" class="btn btn-secondary btn-sm">+ Add Custom Field Rule</button>
        </fieldset>

        <div class="form-actions">
          <button type="submit" id="btn-run-scan" class="btn btn-primary">Run Duplicate &amp; Quality Scan</button>
          <button type="button" id="btn-reset-defaults" class="btn btn-ghost">Reset Defaults</button>
        </div>
      </form>
    </section>

    <!-- Results Dashboard -->
    <section id="results-section" class="card results-panel" aria-labelledby="results-heading" hidden>
      <div class="results-header">
        <div>
          <h2 id="results-heading">2. Scan Findings &amp; Interactive Review</h2>
          <p id="results-subtitle" class="muted"></p>
        </div>
        <div class="export-actions" id="export-actions">
          <a id="dl-csv-all" class="btn btn-secondary btn-sm" href="#" download>Export CSV (All)</a>
          <a id="dl-csv-pairs" class="btn btn-secondary btn-sm" href="#" download>Export Pairs CSV</a>
          <a id="dl-csv-quality" class="btn btn-secondary btn-sm" href="#" download>Export Quality CSV</a>
          <a id="dl-json" class="btn btn-primary btn-sm" href="#" download>Export JSON</a>
        </div>
      </div>

      <!-- KPI Summary Grid -->
      <div id="kpi-grid" class="kpi-grid" aria-label="Scan summary metrics"></div>

      <!-- Filter & Search Bar -->
      <search class="results-search-bar">
        <div class="search-controls">
          <div class="field grow">
            <label for="results-filter-query">Search findings</label>
            <input type="search" id="results-filter-query" placeholder="Filter by name, company, email, Salesforce ID, custom field, or issue..." autocorrect="off" autocapitalize="none" spellcheck="false">
          </div>
          <div class="field">
            <label for="results-confidence-filter">Confidence / Severity</label>
            <select id="results-confidence-filter">
              <option value="all">All levels</option>
              <option value="high">High Confidence</option>
              <option value="medium">Medium Confidence</option>
              <option value="low">Low Confidence</option>
              <option value="error">Quality: Error</option>
              <option value="warning">Quality: Warning</option>
              <option value="info">Quality: Info</option>
            </select>
          </div>
        </div>
      </search>

      <!-- Accessible Tabs -->
      <div class="tabs">
        <div class="tablist" role="tablist" aria-label="Scan findings views">
          <button type="button" role="tab" id="tab-pairs" aria-selected="true" tabindex="0">
            Duplicate Pairs <span class="tab-count" id="count-pairs">0</span>
          </button>
          <button type="button" role="tab" id="tab-clusters" aria-selected="false" tabindex="-1">
            Duplicate Clusters <span class="tab-count" id="count-clusters">0</span>
          </button>
          <button type="button" role="tab" id="tab-quality" aria-selected="false" tabindex="-1">
            Data Quality Issues <span class="tab-count" id="count-quality">0</span>
          </button>
        </div>

        <div class="tab-panels-stack">
          <div role="tabpanel" id="panel-pairs" aria-labelledby="tab-pairs" tabindex="0">
            <div class="panel-inner">
              <div tabindex="0" role="region" aria-labelledby="pairs-table-caption" class="table-wrapper">
                <table class="data-table pairs-table">
                  <caption id="pairs-table-caption" class="visually-hidden">Flagged duplicate record pairs</caption>
                  <thead>
                    <tr>
                      <th scope="col">Score</th>
                      <th scope="col">Left Record</th>
                      <th scope="col">Right Record</th>
                      <th scope="col">Top Signals</th>
                      <th scope="col">Inspect</th>
                    </tr>
                  </thead>
                  <tbody id="pairs-tbody"></tbody>
                </table>
              </div>
              <p id="pairs-empty" class="empty-state" hidden>No duplicate pairs match the current filter.</p>
            </div>
          </div>

          <div role="tabpanel" id="panel-clusters" aria-labelledby="tab-clusters" hidden="until-found">
            <div class="panel-inner">
              <div id="clusters-container" class="clusters-grid"></div>
              <p id="clusters-empty" class="empty-state" hidden>No duplicate clusters found.</p>
            </div>
          </div>

          <div role="tabpanel" id="panel-quality" aria-labelledby="tab-quality" hidden="until-found">
            <div class="panel-inner">
              <div tabindex="0" role="region" aria-labelledby="quality-table-caption" class="table-wrapper">
                <table class="data-table quality-table">
                  <caption id="quality-table-caption" class="visually-hidden">Data quality issues detected in CSV</caption>
                  <thead>
                    <tr>
                      <th scope="col">Severity</th>
                      <th scope="col">Row &amp; ID</th>
                      <th scope="col">Issue Type</th>
                      <th scope="col">Field</th>
                      <th scope="col">Details</th>
                    </tr>
                  </thead>
                  <tbody id="quality-tbody"></tbody>
                </table>
              </div>
              <p id="quality-empty" class="empty-state" hidden>No data quality issues match the current filter.</p>
            </div>
          </div>
        </div>
      </div>
    </section>
  </main>

  <!-- Native Modal Dialog for Side-by-Side Pair Inspection -->
  <dialog id="pair-modal" closedby="any" aria-labelledby="pair-modal-title">
    <div class="modal-header">
      <div>
        <h1 id="pair-modal-title" class="modal-title">Duplicate Pair Comparison</h1>
        <p id="pair-modal-subtitle" class="muted"></p>
      </div>
      <form method="dialog">
        <button type="submit" value="close" class="btn btn-ghost" aria-label="Close comparison dialog" autofocus>Close &times;</button>
      </form>
    </div>
    <div class="modal-body" id="pair-modal-body"></div>
  </dialog>

  <script id="sfdupescan-bootstrap" type="application/json"><?= $bootstrapJson ?></script>
  <script type="module" src="/assets/app.js"></script>
</body>
</html>
