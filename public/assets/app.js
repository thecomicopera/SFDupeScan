'use strict';

const bootstrapEl = document.getElementById('sfdupescan-bootstrap');
const bootstrap = bootstrapEl ? JSON.parse(bootstrapEl.textContent || '{}') : {};

const state = {
  csrfToken: bootstrap.csrf_token || '',
  profiles: bootstrap.profiles || [],
  fieldRoles: bootstrap.field_roles || [],
  detectedHeaders: [],
  detectedMapping: {},
  manualMapping: {},
  lastResult: null,
  exportToken: null,
};

const els = {
  form: document.getElementById('scan-form'),
  statusBanner: document.getElementById('status-banner'),
  profileSelect: document.getElementById('profile-select'),
  profileName: document.getElementById('profile-name'),
  profileDesc: document.getElementById('profile-desc'),
  btnSaveProfile: document.getElementById('btn-save-profile'),
  btnDeleteProfile: document.getElementById('btn-delete-profile'),
  csvFile: document.getElementById('csv-file'),
  sampleFixture: document.getElementById('sample-fixture'),
  detectedMeta: document.getElementById('detected-meta'),
  detectedSourceBadge: document.getElementById('detected-source-badge'),
  detectedObjectBadge: document.getElementById('detected-object-badge'),
  detectedHeadersBadge: document.getElementById('detected-headers-badge'),
  objectType: document.getElementById('object-type'),
  maxBlockSize: document.getElementById('max-block-size'),
  stripPlusTag: document.getElementById('strip-plus-tag'),
  wEmail: document.getElementById('w-email'),
  wName: document.getElementById('w-name'),
  wPhone: document.getElementById('w-phone'),
  wAddress: document.getElementById('w-address'),
  wSfid: document.getElementById('w-sfid'),
  tHigh: document.getElementById('t-high'),
  tMedium: document.getElementById('t-medium'),
  tLow: document.getElementById('t-low'),
  mappingGrid: document.getElementById('column-mapping-grid'),
  headersDatalist: document.getElementById('csv-headers-datalist'),
  customRulesList: document.getElementById('custom-rules-list'),
  btnAddCustomRule: document.getElementById('btn-add-custom-rule'),
  btnRunScan: document.getElementById('btn-run-scan'),
  btnResetDefaults: document.getElementById('btn-reset-defaults'),
  resultsSection: document.getElementById('results-section'),
  resultsSubtitle: document.getElementById('results-subtitle'),
  kpiGrid: document.getElementById('kpi-grid'),
  dlCsvAll: document.getElementById('dl-csv-all'),
  dlCsvPairs: document.getElementById('dl-csv-pairs'),
  dlCsvQuality: document.getElementById('dl-csv-quality'),
  dlJson: document.getElementById('dl-json'),
  filterQuery: document.getElementById('results-filter-query'),
  filterLevel: document.getElementById('results-confidence-filter'),
  countPairs: document.getElementById('count-pairs'),
  countClusters: document.getElementById('count-clusters'),
  countQuality: document.getElementById('count-quality'),
  pairsTbody: document.getElementById('pairs-tbody'),
  pairsEmpty: document.getElementById('pairs-empty'),
  clustersContainer: document.getElementById('clusters-container'),
  clustersEmpty: document.getElementById('clusters-empty'),
  qualityTbody: document.getElementById('quality-tbody'),
  qualityEmpty: document.getElementById('quality-empty'),
  pairModal: document.getElementById('pair-modal'),
  pairModalTitle: document.getElementById('pair-modal-title'),
  pairModalSubtitle: document.getElementById('pair-modal-subtitle'),
  pairModalBody: document.getElementById('pair-modal-body'),
};

function setStatus(message, tone = 'info') {
  if (!message) {
    els.statusBanner.hidden = true;
    return;
  }
  els.statusBanner.textContent = message;
  els.statusBanner.dataset.tone = tone;
  els.statusBanner.hidden = false;
}

function escapeHtml(value) {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

function addCustomRuleRow(rule = {}) {
  const row = document.createElement('div');
  row.className = 'custom-rule-row';

  const modeVal = rule.mode || 'normalized_exact';
  const effectVal = rule.effect || 'boost';
  const paramVal = modeVal === 'numeric_proximity'
    ? (rule.numeric_tolerance ?? 5)
    : (rule.fuzzy_threshold ?? 0.75);

  row.innerHTML = `
    <div class="field">
      <label>CSV Column Header</label>
      <input type="text" class="cr-field" list="csv-headers-datalist" value="${escapeHtml(rule.field || '')}" placeholder="e.g. Custom_External_ID__c" autocorrect="off" autocapitalize="none" spellcheck="false">
    </div>
    <div class="field">
      <label>Match Mode</label>
      <select class="cr-mode">
        <option value="exact" ${modeVal === 'exact' ? 'selected' : ''}>Exact Match</option>
        <option value="normalized_exact" ${modeVal === 'normalized_exact' ? 'selected' : ''}>Normalized Exact</option>
        <option value="fuzzy" ${modeVal === 'fuzzy' ? 'selected' : ''}>Fuzzy Similarity</option>
        <option value="numeric_proximity" ${modeVal === 'numeric_proximity' ? 'selected' : ''}>Numeric Proximity</option>
        <option value="contains" ${modeVal === 'contains' ? 'selected' : ''}>Contains Substring</option>
      </select>
    </div>
    <div class="field">
      <label>Points</label>
      <input type="number" class="cr-weight" min="0" max="100" step="1" value="${escapeHtml(rule.weight ?? 15)}">
    </div>
    <div class="field">
      <label>Effect</label>
      <select class="cr-effect">
        <option value="boost" ${effectVal === 'boost' ? 'selected' : ''}>Boost (+)</option>
        <option value="penalize" ${effectVal === 'penalize' ? 'selected' : ''}>Penalize (-)</option>
      </select>
    </div>
    <div class="field">
      <label class="cr-param-label">${modeVal === 'numeric_proximity' ? 'Tolerance (±)' : 'Fuzzy Min'}</label>
      <input type="number" class="cr-param" min="0" step="any" value="${escapeHtml(paramVal)}">
    </div>
    <button type="button" class="btn btn-ghost-danger btn-sm cr-remove" aria-label="Remove custom rule">Remove</button>
  `;

  const modeSelect = row.querySelector('.cr-mode');
  const paramLabel = row.querySelector('.cr-param-label');
  const paramInput = row.querySelector('.cr-param');
  modeSelect.addEventListener('change', () => {
    if (modeSelect.value === 'numeric_proximity') {
      paramLabel.textContent = 'Tolerance (±)';
      if (Number(paramInput.value) <= 1) paramInput.value = '500';
    } else {
      paramLabel.textContent = 'Fuzzy Min';
      if (Number(paramInput.value) > 1) paramInput.value = '0.75';
    }
  });

  row.querySelector('.cr-remove').addEventListener('click', () => {
    row.remove();
  });

  els.customRulesList.appendChild(row);
}

function collectCustomRules() {
  const rules = [];
  for (const row of els.customRulesList.querySelectorAll('.custom-rule-row')) {
    const field = row.querySelector('.cr-field').value.trim();
    if (!field) continue;
    const mode = row.querySelector('.cr-mode').value;
    const weight = Number(row.querySelector('.cr-weight').value || 0);
    const effect = row.querySelector('.cr-effect').value;
    const param = Number(row.querySelector('.cr-param').value || 0);
    rules.push({
      field,
      mode,
      weight,
      effect,
      fuzzy_threshold: mode === 'numeric_proximity' ? 0.75 : Math.min(1, Math.max(0.1, param || 0.75)),
      numeric_tolerance: mode === 'numeric_proximity' ? Math.max(0, param) : 5.0,
    });
  }
  return rules;
}

function collectColumnMapping() {
  const mapping = {};
  for (const select of els.mappingGrid.querySelectorAll('select[data-role]')) {
    const role = select.dataset.role;
    const value = select.value;
    if (value !== '__auto__') {
      mapping[role] = value;
    }
  }
  return mapping;
}

function buildConfigPayload() {
  return {
    name: els.profileName.value.trim() || 'Custom Profile',
    description: els.profileDesc.value.trim(),
    object_type: els.objectType.value,
    weights: {
      email_domain: Number(els.wEmail.value || 0),
      name_company: Number(els.wName.value || 0),
      phone: Number(els.wPhone.value || 0),
      address: Number(els.wAddress.value || 0),
      salesforce_id_bonus: Number(els.wSfid.value || 0),
    },
    thresholds: {
      high: Number(els.tHigh.value || 80),
      medium: Number(els.tMedium.value || 55),
      low: Number(els.tLow.value || 35),
    },
    column_mapping: collectColumnMapping(),
    custom_rules: collectCustomRules(),
    strip_email_plus_tag: els.stripPlusTag.checked,
    max_block_size: Number(els.maxBlockSize.value || 250),
  };
}

function applyConfigToForm(cfg) {
  els.profileName.value = cfg.name || 'Custom Profile';
  els.profileDesc.value = cfg.description || '';
  els.objectType.value = cfg.object_type || 'auto';
  els.maxBlockSize.value = cfg.max_block_size ?? 250;
  els.stripPlusTag.checked = cfg.strip_email_plus_tag !== false;

  const w = cfg.weights || {};
  els.wEmail.value = w.email_domain ?? 35;
  els.wName.value = w.name_company ?? 30;
  els.wPhone.value = w.phone ?? 20;
  els.wAddress.value = w.address ?? 15;
  els.wSfid.value = w.salesforce_id_bonus ?? 40;

  const t = cfg.thresholds || {};
  els.tHigh.value = t.high ?? 80;
  els.tMedium.value = t.medium ?? 55;
  els.tLow.value = t.low ?? 35;

  state.manualMapping = cfg.column_mapping || {};
  renderMappingControls();

  els.customRulesList.innerHTML = '';
  for (const rule of cfg.custom_rules || []) {
    addCustomRuleRow(rule);
  }
}

function renderProfileDropdown(selectedSlug = '') {
  const current = selectedSlug || els.profileSelect.value;
  els.profileSelect.innerHTML = '<option value="">— Custom / Unsaved —</option>';
  for (const p of state.profiles) {
    const opt = document.createElement('option');
    opt.value = p.slug;
    opt.textContent = `${p.name} (${p.object_type}, ${p.custom_rule_count} custom)`;
    if (p.slug === current) opt.selected = true;
    els.profileSelect.appendChild(opt);
  }
  els.btnDeleteProfile.disabled = !els.profileSelect.value;
}

function renderMappingControls() {
  if (!state.detectedHeaders.length) {
    els.mappingGrid.innerHTML = '<p class="muted">Select a CSV file or sample fixture to inspect headers and configure column mappings.</p>';
    return;
  }

  els.headersDatalist.innerHTML = '';
  for (const header of state.detectedHeaders) {
    const opt = document.createElement('option');
    opt.value = header;
    els.headersDatalist.appendChild(opt);
  }

  els.mappingGrid.innerHTML = '';
  for (const role of state.fieldRoles) {
    const detected = state.detectedMapping[role.value] || '';
    const manual = Object.hasOwn(state.manualMapping, role.value) ? state.manualMapping[role.value] : '__auto__';

    const wrap = document.createElement('div');
    wrap.className = 'field';
    const selectId = `map-${role.value}`;
    const label = document.createElement('label');
    label.setAttribute('for', selectId);
    label.textContent = role.label;

    const select = document.createElement('select');
    select.id = selectId;
    select.dataset.role = role.value;

    const autoOpt = document.createElement('option');
    autoOpt.value = '__auto__';
    autoOpt.textContent = detected ? `Auto (${detected})` : 'Auto (unmapped)';
    select.appendChild(autoOpt);

    const noneOpt = document.createElement('option');
    noneOpt.value = '';
    noneOpt.textContent = '— Ignore / Unmap —';
    select.appendChild(noneOpt);

    for (const h of state.detectedHeaders) {
      const opt = document.createElement('option');
      opt.value = h;
      opt.textContent = h;
      select.appendChild(opt);
    }

    select.value = manual;
    wrap.append(label, select);
    els.mappingGrid.appendChild(wrap);
  }
}

async function inspectCurrentSource() {
  const hasFile = els.csvFile.files && els.csvFile.files.length > 0;
  const fixtureKey = els.sampleFixture.value;
  if (!hasFile && !fixtureKey) {
    els.detectedMeta.hidden = true;
    return;
  }

  const fd = new FormData();
  if (hasFile) {
    fd.append('csv_file', els.csvFile.files[0]);
  } else {
    fd.append('sample_fixture', fixtureKey);
  }

  setStatus('Inspecting CSV headers and detecting Salesforce columns...', 'info');
  try {
    const res = await fetch('/api/inspect', {
      method: 'POST',
      headers: { 'X-CSRF-Token': state.csrfToken },
      body: fd,
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Header inspection failed.');

    state.detectedHeaders = data.headers || [];
    state.detectedMapping = data.detected_mapping || {};
    renderMappingControls();

    els.detectedSourceBadge.textContent = `File: ${data.source_name}`;
    els.detectedObjectBadge.textContent = `Detected: ${data.detected_object_label}`;
    els.detectedHeadersBadge.textContent = `${state.detectedHeaders.length} columns`;
    els.detectedMeta.hidden = false;
    setStatus(`Inspected "${data.source_name}" — detected ${data.detected_object_label} with ${state.detectedHeaders.length} columns.`, 'success');
  } catch (err) {
    setStatus(err.message, 'error');
  }
}

async function runScan(event) {
  event.preventDefault();
  const hasFile = els.csvFile.files && els.csvFile.files.length > 0;
  const fixtureKey = els.sampleFixture.value;
  if (!hasFile && !fixtureKey) {
    setStatus('Please upload a CSV file or select a sample fixture before running a scan.', 'error');
    els.csvFile.focus();
    return;
  }

  const fd = new FormData();
  if (hasFile) {
    fd.append('csv_file', els.csvFile.files[0]);
  } else {
    fd.append('sample_fixture', fixtureKey);
  }
  fd.append('config', JSON.stringify(buildConfigPayload()));

  els.btnRunScan.disabled = true;
  setStatus('Streaming CSV, generating blocking keys, and scoring candidate pairs...', 'info');

  try {
    const res = await fetch('/api/scan', {
      method: 'POST',
      headers: { 'X-CSRF-Token': state.csrfToken },
      body: fd,
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Scan failed.');

    state.lastResult = data.result;
    state.exportToken = data.export_token;
    renderResults();
    setStatus(
      `Scan complete in ${data.result.stats.duration_ms} ms: ${data.result.stats.flagged_pairs} duplicate pairs, ${data.result.stats.cluster_count} clusters, ${data.result.stats.quality_issue_count} quality issues.`,
      'success',
    );
    els.resultsSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
  } catch (err) {
    setStatus(err.message, 'error');
  } finally {
    els.btnRunScan.disabled = false;
  }
}

function renderResults() {
  const result = state.lastResult;
  if (!result) return;

  els.resultsSection.hidden = false;
  const s = result.stats;

  els.resultsSubtitle.textContent =
    `${result.source_name} · ${result.detected_object_label} · Profile "${result.config.name}" · ${s.duration_ms} ms`;

  const token = state.exportToken;
  els.dlCsvAll.href = `/api/export/${token}?format=csv&section=all`;
  els.dlCsvPairs.href = `/api/export/${token}?format=csv&section=pairs`;
  els.dlCsvQuality.href = `/api/export/${token}?format=csv&section=quality`;
  els.dlJson.href = `/api/export/${token}?format=json`;

  els.kpiGrid.innerHTML = `
    <div class="kpi-card">
      <div class="kpi-label">Rows Streamed</div>
      <div class="kpi-value">${s.total_rows}</div>
      <div class="kpi-sub">Peak ${(s.peak_memory_bytes / 1048576).toFixed(1)} MB</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Duplicate Pairs</div>
      <div class="kpi-value">${s.flagged_pairs}</div>
      <div class="kpi-sub">${s.high_confidence_pairs} High · ${s.medium_confidence_pairs} Med · ${s.low_confidence_pairs} Low</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Duplicate Clusters</div>
      <div class="kpi-value">${s.cluster_count}</div>
      <div class="kpi-sub">Connected record groups</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Quality Issues</div>
      <div class="kpi-value">${s.quality_issue_count}</div>
      <div class="kpi-sub">${s.error_issue_count} Errors · ${s.warning_issue_count} Warn · ${s.info_issue_count} Info</div>
    </div>
    <div class="kpi-card">
      <div class="kpi-label">Blocking Efficiency</div>
      <div class="kpi-value">${s.blocking_reduction_percent}%</div>
      <div class="kpi-sub">${s.candidate_pairs_evaluated} / ${s.total_possible_pairs} pairs checked</div>
    </div>
  `;

  els.countPairs.textContent = String(result.pairs.length);
  els.countClusters.textContent = String(result.clusters.length);
  els.countQuality.textContent = String(result.quality_issues.length);

  renderFilteredFindings();
}

function renderFilteredFindings() {
  const result = state.lastResult;
  if (!result) return;

  const query = els.filterQuery.value.trim().toLowerCase();
  const level = els.filterLevel.value;

  // 1. Pairs
  const filteredPairs = result.pairs.filter((pair) => {
    if (['high', 'medium', 'low'].includes(level) && pair.confidence !== level) return false;
    if (!query) return true;
    const blob = JSON.stringify(pair).toLowerCase();
    return blob.includes(query);
  });

  els.pairsTbody.innerHTML = '';
  els.pairsEmpty.hidden = filteredPairs.length > 0;

  filteredPairs.forEach((pair) => {
    const originalIdx = result.pairs.indexOf(pair);
    const tr = document.createElement('tr');
    const signalsHtml = pair.breakdown.slice(0, 4).map((b) => {
      const sign = b.points >= 0 ? '+' : '';
      const cls = b.is_penalty ? 'pill-error' : (b.is_custom ? 'pill-ok' : 'pill-neutral');
      return `<span class="pill ${cls}">${escapeHtml(b.label)}: ${sign}${b.points}</span>`;
    }).join('');

    tr.innerHTML = `
      <td data-label="Score">
        <span class="pill pill-${escapeHtml(pair.confidence)}">${escapeHtml(pair.confidence_label)} · ${pair.score}</span>
      </td>
      <td data-label="Left Record">
        <div class="record-cell-title">Row #${pair.left.row_number} — ${escapeHtml(pair.left.display_label)}</div>
        <div class="record-cell-meta">${escapeHtml(pair.left.id || 'No ID')} · ${escapeHtml(pair.left.email || pair.left.phone || pair.left.website || '')}</div>
      </td>
      <td data-label="Right Record">
        <div class="record-cell-title">Row #${pair.right.row_number} — ${escapeHtml(pair.right.display_label)}</div>
        <div class="record-cell-meta">${escapeHtml(pair.right.id || 'No ID')} · ${escapeHtml(pair.right.email || pair.right.phone || pair.right.website || '')}</div>
      </td>
      <td data-label="Top Signals">
        <div class="signal-list">${signalsHtml}</div>
      </td>
      <td data-label="Inspect">
        <button type="button" class="btn btn-secondary btn-sm btn-inspect-pair" data-pair-idx="${originalIdx}">Compare</button>
      </td>
    `;
    els.pairsTbody.appendChild(tr);
  });

  // 2. Clusters
  const filteredClusters = result.clusters.filter((cluster) => {
    if (['high', 'medium', 'low'].includes(level) && cluster.confidence !== level) return false;
    if (!query) return true;
    return JSON.stringify(cluster).toLowerCase().includes(query);
  });

  els.clustersContainer.innerHTML = '';
  els.clustersEmpty.hidden = filteredClusters.length > 0;

  for (const cluster of filteredClusters) {
    const card = document.createElement('article');
    card.className = 'cluster-card';
    const membersHtml = cluster.records.map((rec) => {
      const isMaster = rec.row_number === cluster.suggested_master_row;
      return `
        <li class="cluster-member ${isMaster ? 'cluster-member-master' : ''}">
          <div>
            <strong>Row #${rec.row_number}</strong> · ${escapeHtml(rec.display_label)}
            ${isMaster ? '<span class="pill pill-ok">Suggested Master</span>' : ''}
          </div>
          <div class="record-cell-meta">
            ID: ${escapeHtml(rec.id || '—')} · Email: ${escapeHtml(rec.email || '—')} · Phone: ${escapeHtml(rec.phone || '—')}
          </div>
        </li>
      `;
    }).join('');

    card.innerHTML = `
      <div class="cluster-head">
        <strong>Cluster #${cluster.cluster_id} (${cluster.size} records)</strong>
        <span class="pill pill-${escapeHtml(cluster.confidence)}">${escapeHtml(cluster.confidence_label)} · Max ${cluster.max_score}</span>
      </div>
      <ul class="cluster-members">${membersHtml}</ul>
    `;
    els.clustersContainer.appendChild(card);
  }

  // 3. Quality Issues
  const filteredIssues = result.quality_issues.filter((issue) => {
    if (['error', 'warning', 'info'].includes(level) && issue.severity !== level) return false;
    if (!query) return true;
    return JSON.stringify(issue).toLowerCase().includes(query);
  });

  els.qualityTbody.innerHTML = '';
  els.qualityEmpty.hidden = filteredIssues.length > 0;

  for (const issue of filteredIssues) {
    const tr = document.createElement('tr');
    tr.innerHTML = `
      <td data-label="Severity"><span class="pill pill-${escapeHtml(issue.severity)}">${escapeHtml(issue.severity.toUpperCase())}</span></td>
      <td data-label="Row & ID"><strong>Row #${issue.row_number}</strong><div class="record-cell-meta">${escapeHtml(issue.record_id)}</div></td>
      <td data-label="Issue Type">${escapeHtml(issue.code_label)}</td>
      <td data-label="Field"><code>${escapeHtml(issue.field)}</code></td>
      <td data-label="Details">
        <div>${escapeHtml(issue.message)}</div>
        ${issue.value ? `<div class="record-cell-meta">Value: <code>${escapeHtml(issue.value)}</code></div>` : ''}
      </td>
    `;
    els.qualityTbody.appendChild(tr);
  }
}

function openPairModal(pairIndex) {
  const pair = state.lastResult?.pairs?.[pairIndex];
  if (!pair) return;

  els.pairModalTitle.textContent = `Duplicate Pair · Score ${pair.score}/100 (${pair.confidence_label})`;
  els.pairModalSubtitle.textContent =
    `Row #${pair.left.row_number} (${pair.left.id || 'no ID'}) vs Row #${pair.right.row_number} (${pair.right.id || 'no ID'})`;

  const breakdownHtml = pair.breakdown.map((b) => {
    const sign = b.points >= 0 ? '+' : '';
    const pillCls = b.is_penalty ? 'pill-error' : (b.is_custom ? 'pill-ok' : 'pill-info');
    return `
      <div class="breakdown-row">
        <div>
          <strong>${escapeHtml(b.label)}</strong>
          <div class="record-cell-meta">${escapeHtml(b.reason)}</div>
        </div>
        <span class="pill ${pillCls}">${sign}${b.points} / ${b.max_points}</span>
      </div>
    `;
  }).join('');

  const blockingHtml = pair.matched_blocking_keys.map((k) => `<span class="pill pill-neutral"><code>${escapeHtml(k)}</code></span>`).join('');

  const allFieldNames = Array.from(new Set([
    ...Object.keys(pair.left.display_fields || {}),
    ...Object.keys(pair.right.display_fields || {}),
  ]));

  const diffRowsHtml = allFieldNames.map((field) => {
    const leftVal = pair.left.display_fields?.[field] ?? '';
    const rightVal = pair.right.display_fields?.[field] ?? '';
    const cls = leftVal === rightVal
      ? (leftVal !== '' ? 'diff-same' : '')
      : 'diff-changed';
    return `
      <tr class="${cls}">
        <td><strong>${escapeHtml(field)}</strong></td>
        <td>${escapeHtml(leftVal || '—')}</td>
        <td>${escapeHtml(rightVal || '—')}</td>
      </tr>
    `;
  }).join('');

  els.pairModalBody.innerHTML = `
    <section>
      <h2>Score Breakdown</h2>
      <div class="breakdown-grid">${breakdownHtml || '<p class="muted">No rule details.</p>'}</div>
    </section>
    <section>
      <h2>Matched Blocking Keys</h2>
      <div class="signal-list">${blockingHtml}</div>
    </section>
    <section>
      <h2>Side-by-Side Field Comparison</h2>
      <div class="table-wrapper" tabindex="0" role="region" aria-label="Field comparison table">
        <table class="data-table">
          <thead>
            <tr>
              <th scope="col">CSV Column</th>
              <th scope="col">Row #${pair.left.row_number}</th>
              <th scope="col">Row #${pair.right.row_number}</th>
            </tr>
          </thead>
          <tbody>${diffRowsHtml}</tbody>
        </table>
      </div>
    </section>
  `;

  els.pairModal.showModal();
}

// Accessible tabs controller (with hidden="until-found" + beforematch sync)
function initTabs() {
  const tablist = document.querySelector('[role="tablist"]');
  if (!tablist) return;
  const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
  const panels = tabs.map((tab) => document.querySelector(`[role="tabpanel"][aria-labelledby="${tab.id}"]`));

  function selectTab(targetTab, focusTab = false) {
    tabs.forEach((tab, idx) => {
      const active = tab === targetTab;
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      const panel = panels[idx];
      if (panel) {
        if (active) {
          panel.removeAttribute('hidden');
          panel.tabIndex = 0;
        } else {
          panel.setAttribute('hidden', 'until-found');
          panel.removeAttribute('tabindex');
        }
      }
    });
    if (focusTab) {
      targetTab.focus();
    }
  }

  tabs.forEach((tab, idx) => {
    tab.addEventListener('click', () => selectTab(tab));
    tab.addEventListener('keydown', (e) => {
      let nextIdx = null;
      if (e.key === 'ArrowRight') nextIdx = (idx + 1) % tabs.length;
      else if (e.key === 'ArrowLeft') nextIdx = (idx - 1 + tabs.length) % tabs.length;
      else if (e.key === 'Home') nextIdx = 0;
      else if (e.key === 'End') nextIdx = tabs.length - 1;

      if (nextIdx !== null) {
        e.preventDefault();
        selectTab(tabs[nextIdx], true);
      }
    });
  });

  panels.forEach((panel, idx) => {
    panel?.addEventListener('beforematch', () => selectTab(tabs[idx]));
  });
}

// Fallback for <dialog closedby="any"> on browsers without native closedBy support
function initDialogClosedByFallback() {
  if ('closedBy' in HTMLDialogElement.prototype) return;
  const outside = (e, dialog) => {
    const r = dialog.getBoundingClientRect();
    return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
  };
  for (const dialog of document.querySelectorAll('dialog[closedby="any"]')) {
    let pressedOutside = false;
    dialog.addEventListener('pointerdown', (e) => { pressedOutside = outside(e, dialog); });
    dialog.addEventListener('pointerup', (e) => {
      if (pressedOutside && outside(e, dialog)) dialog.close();
    });
  }
}

// Event bindings
els.profileSelect.addEventListener('change', () => {
  const slug = els.profileSelect.value;
  els.btnDeleteProfile.disabled = !slug;
  const found = state.profiles.find((p) => p.slug === slug);
  if (found) {
    applyConfigToForm(found.config);
    setStatus(`Loaded rule profile "${found.name}".`, 'info');
  }
});

els.btnSaveProfile.addEventListener('click', async () => {
  const payload = buildConfigPayload();
  if (els.profileSelect.value) {
    payload.slug = els.profileSelect.value;
  }
  try {
    const res = await fetch('/api/profiles', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': state.csrfToken,
      },
      body: JSON.stringify(payload),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Failed to save profile.');
    state.profiles = data.profiles || [];
    renderProfileDropdown(data.slug);
    setStatus(`Saved rule profile "${payload.name}" (${data.slug}.json).`, 'success');
  } catch (err) {
    setStatus(err.message, 'error');
  }
});

els.btnDeleteProfile.addEventListener('click', async () => {
  const slug = els.profileSelect.value;
  if (!slug) return;
  try {
    const res = await fetch('/api/profiles/delete', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': state.csrfToken,
      },
      body: JSON.stringify({ slug }),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Failed to delete profile.');
    state.profiles = data.profiles || [];
    renderProfileDropdown('');
    setStatus(`Deleted profile "${slug}".`, 'info');
  } catch (err) {
    setStatus(err.message, 'error');
  }
});

els.csvFile.addEventListener('change', () => {
  if (els.csvFile.files?.length) {
    els.sampleFixture.value = '';
    inspectCurrentSource();
  }
});

els.sampleFixture.addEventListener('change', () => {
  if (els.sampleFixture.value) {
    els.csvFile.value = '';
    inspectCurrentSource();
  }
});

els.btnAddCustomRule.addEventListener('click', () => addCustomRuleRow());
els.btnResetDefaults.addEventListener('click', () => {
  els.profileSelect.value = '';
  els.btnDeleteProfile.disabled = true;
  applyConfigToForm({
    name: 'Default Profile',
    description: '',
    object_type: 'auto',
    weights: { email_domain: 35, name_company: 30, phone: 20, address: 15, salesforce_id_bonus: 40 },
    thresholds: { high: 80, medium: 55, low: 35 },
    column_mapping: {},
    custom_rules: [],
    strip_email_plus_tag: true,
    max_block_size: 250,
  });
  setStatus('Reset rules and weights to defaults.', 'info');
});

els.form.addEventListener('submit', runScan);
els.filterQuery.addEventListener('input', renderFilteredFindings);
els.filterLevel.addEventListener('change', renderFilteredFindings);

els.pairsTbody.addEventListener('click', (e) => {
  const btn = e.target.closest('.btn-inspect-pair');
  if (btn) {
    openPairModal(Number(btn.dataset.pairIdx));
  }
});

els.pairModal.addEventListener('close', () => {
  els.pairModal.returnValue = '';
});

initTabs();
initDialogClosedByFallback();
