# SFDupeScan

A **zero-dependency** Salesforce CSV duplicate and data-quality scanner (Web UI + CLI) for **PHP 8.2+** with strict typing (`declare(strict_types=1)`), streaming CSV I/O, multi-pass blocking, weighted duplicate scoring, custom field scoring rules, and reusable JSON/YAML profiles.

## Minimal-Dependency Deployment

- **Runtime requirement**: Only **PHP 8.2+** (tested on PHP 8.2–8.5).
- **Zero third-party runtime packages**: Ships with a built-in PSR-4 autoloader ([src/bootstrap.php](src/bootstrap.php)).
- **No Composer, `vendor/`, `ext-openssl`, `ext-mbstring`, `ext-uri`, or Node.js required** to deploy or run the Web UI, CLI scanner, or standalone self-test.
- `ext-mbstring` and `ext-iconv` are used opportunistically if installed, with clean built-in fallbacks.

## Highlights

- **Streaming CSV Processing**: Uses `fgetcsv(..., escape: '')` / `fputcsv(..., escape: '')` to stream uploads and exports cleanly—handling UTF-8 BOMs, RFC 4180 quoted multiline fields, and 15-character / 18-character Salesforce IDs (with full checksum canonicalization).
- **Sub-Quadratic Blocking Engine**: Generates multi-pass blocking keys (Salesforce 15-char ID, normalized email, corporate email/website domain excluding free providers like Gmail, phone last-7 & prefix, 3-char name/company prefixes, postal code, and custom-field keys) with super-block protection to avoid $O(N^2)$ comparisons. AKA, if you have a bunch of exact matches, dont bother comparing against each one.
- **Weighted Scoring & Data-Quality Checks**:
  - Scores candidate pairs on a 0–100 scale across Email/Domain, Name/Company (Levenshtein + `similar_text` + token overlap), Phone, Mailing/Billing Address, and Salesforce ID match.
  - Flags missing required fields, malformed emails/phones/URLs, invalid/stale/mismatched/duplicate Salesforce IDs, whitespace anomalies, and case anomalies.
  - Groups duplicate pairs into connected clusters via Union-Find and suggests a survivorship master record.
- **Custom Field Scoring & Saved Profiles**:
  - Match any CSV header (e.g., `Custom_External_ID__c`, `Annual_ARR__c`, `Do_Not_Merge_Tag__c`) using `exact`, `normalized_exact`, `fuzzy`, `numeric_proximity`, or `contains`, with `boost` (`+`) or `penalize` (`-`) effects.
  - Save, reload, and delete JSON rule profiles in `profiles/` (and load `.json` or `.yaml` profiles from CLI).

## Quick Start (No Composer or OpenSSL Needed)

### 1. Run the Web UI

```bash
php -S 127.0.0.1:8085 -t public public/index.php
```

Open `http://127.0.0.1:8085` in your browser. Upload any Salesforce CSV export or pick one of the bundled fixtures (`leads_sample.csv`, `contacts_sample.csv`, `accounts_sample.csv`) to test immediately.

### 2. Run the CLI Scanner

```bash
# List saved rule profiles
php bin/sf-dupescan profiles

# Scan a Lead export with the default-leads JSON profile
php bin/sf-dupescan scan fixtures/leads_sample.csv --profile=default-leads

# Scan an Account export and stream a CSV report to disk
php bin/sf-dupescan scan fixtures/accounts_sample.csv --profile=accounts-b2b --format=csv --output=accounts-report.csv

# Scan using a YAML profile + ad-hoc CLI custom field rule & manual column mapping
php bin/sf-dupescan scan fixtures/leads_sample.csv \
  --profile=fixtures/custom_profile.yaml \
  --map=email:Email \
  --custom-rule=Territory_Code__c:exact:10:boost
```

### 3. Verify Your Deployment

```bash
# Zero-dependency standalone self-test (no Composer, OpenSSL, or mbstring needed)
php bin/selftest
```

### 4. Optional Development Tools (PHPUnit & PHPStan)

If you have Composer (with `ext-openssl`) and `ext-mbstring` installed locally for development:

```bash
composer install
composer test
composer stan
```
