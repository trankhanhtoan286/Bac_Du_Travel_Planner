/**
 * BẮC DU AI TRAVEL ASSISTANT — HYBRID CHATBOT + 4-FILTER CONSTRAINT ENGINE
 * - Bilingual (Vietnamese / American English via document.documentElement.lang)
 * - 2-way sync between natural-language chat & 4 hard constraints (Province, Days, Pax, Budget + Style)
 * - Strict DOM XSS protection (textContent / escaped strings only)
 */
(function () {
  const cfg = window.BACDU_AI_CONFIG || null;
  if (!cfg) return;

  const isEn = () => (document.documentElement.lang || '').toLowerCase().startsWith('en');
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (ch) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]
  ));

  const fmtVnd = (n) => {
    const val = Math.round(Number(n) || 0);
    if (val <= 0) return isEn() ? 'Free' : 'Miễn phí';
    if (isEn()) return val.toLocaleString('en-US') + ' VND';
    return val.toLocaleString('vi-VN') + ' đ';
  };

  const L = isEn() ? {
    fabLabel: 'AI Trip Planner',
    title: 'Bac Du AI Assistant',
    subtitle: 'Budget · Time · Group Size',
    toggleFilter: 'Toggle 4-Constraint Filters',
    closeLabel: 'Close AI Assistant',
    provLabel: '01 · Destination',
    daysLabel: '02 · Duration',
    paxLabel: '03 · Travelers',
    budgetLabel: '04 · Max Budget (VND)',
    runBtn: 'Generate Budget Itinerary',
    placeholder: 'e.g., 4 people to Moc Chau 2D1N budget 5M...',
    sendLabel: 'Send message',
    welcome: 'Hi! Pick your 4 constraints above or chat naturally (destination, days, group size, budget) — I will build a real Northern Vietnam itinerary that stays within your budget.',
    prompts: [
      '4 people to Moc Chau 2D1N, 5M VND, cloud hunting',
      '2 people Ninh Binh 2D1N, 3.5M VND, foodie',
      '6 people Ha Giang 3D2N, 12M VND, budget-friendly',
    ],
    styles: [
      { id: 'balanced', label: 'Balanced' },
      { id: 'cloud', label: 'Cloud & Nature' },
      { id: 'food', label: 'Foodie' },
      { id: 'relax', label: 'Relax' },
      { id: 'budget', label: 'Budget' },
    ],
    daysOpts: [
      { v: 1, t: '1 Day (Day Trip)' },
      { v: 2, t: '2D1N (Weekend)' },
      { v: 3, t: '3D2N' },
      { v: 4, t: '4D3N' },
      { v: 5, t: '5D4N' },
    ],
    estLabel: 'Estimated',
    capLabel: 'Budget Cap',
    stay: 'Stay',
    food: 'Food',
    sights: 'Tickets',
    transport: 'Transport',
    saveBtn: 'Save to My Trips (1-Click)',
    saveLoginBtn: 'Sign In to Save Trip',
    saving: 'Saving itinerary...',
    thinking: 'Optimizing stops, schedule, and costs...',
    errGeneric: 'Unable to reach AI planner right now. Please try again.',
    modeKira: 'Kira AI + DB',
    modeGemini: 'Gemini AI + DB',
    modeCompat: 'AI + DB',
    modePhp: 'Smart DB Engine',
  } : {
    fabLabel: 'Trợ lý AI Lập lịch',
    title: 'Trợ lý Bắc Du AI',
    subtitle: 'Ngân sách · Thời gian · Số người',
    toggleFilter: 'Ẩn / Hiện bộ lọc 4 ràng buộc',
    closeLabel: 'Đóng Trợ lý AI',
    provLabel: '01 · Điểm đến miền Bắc',
    daysLabel: '02 · Thời gian đi',
    paxLabel: '03 · Số người',
    budgetLabel: '04 · Ngân sách tối đa (VNĐ)',
    runBtn: 'Gợi ý lịch trình theo bộ lọc',
    placeholder: 'VD: 4 người đi Mộc Châu 2N1Đ ngân sách 5 triệu...',
    sendLabel: 'Gửi yêu cầu',
    welcome: 'Chào bạn! Hãy chọn nhanh 4 bộ lọc phía trên hoặc nhắn tự nhiên (điểm đến, số ngày, số người, số tiền) — mình sẽ xếp lịch trình từ 73 địa điểm thật sao cho không vượt ngân sách.',
    prompts: [
      '4 người đi Mộc Châu 2N1Đ ngân sách 5 triệu, săn mây',
      '2 người đi Ninh Bình 2N1Đ tầm 3.5 triệu, thích ẩm thực',
      '6 người đi Hà Giang 3N2Đ ngân sách 12 triệu, tiết kiệm',
    ],
    styles: [
      { id: 'balanced', label: 'Cân bằng' },
      { id: 'cloud', label: 'Săn mây' },
      { id: 'food', label: 'Ẩm thực' },
      { id: 'relax', label: 'Nghỉ dưỡng' },
      { id: 'budget', label: 'Tiết kiệm' },
    ],
    daysOpts: [
      { v: 1, t: '1 Ngày (Đi về trong ngày)' },
      { v: 2, t: '2 Ngày 1 Đêm' },
      { v: 3, t: '3 Ngày 2 Đêm' },
      { v: 4, t: '4 Ngày 3 Đêm' },
      { v: 5, t: '5 Ngày 4 Đêm' },
    ],
    estLabel: 'Dự kiến',
    capLabel: 'Trần ngân sách',
    stay: 'Lưu trú',
    food: 'Ăn uống',
    sights: 'Vé/Tham quan',
    transport: 'Di chuyển',
    saveBtn: 'Lưu thành chuyến đi của tôi',
    saveLoginBtn: 'Đăng nhập để lưu chuyến đi',
    saving: 'Đang lưu chuyến đi...',
    thinking: 'Đang cân đối địa điểm, khung giờ và chi phí...',
    errGeneric: 'Không thể kết nối Trợ lý AI lúc này. Vui lòng thử lại.',
    modeKira: 'Kira AI + CSDL',
    modeGemini: 'Gemini AI + CSDL',
    modeCompat: 'AI + CSDL',
    modePhp: 'Smart Planner CSDL',
  };

  let activeStyle = 'balanced';
  let isBusy = false;

  // Build Floating Launcher Button
  const fab = document.createElement('button');
  fab.type = 'button';
  fab.className = 'bd-ai-fab';
  fab.id = 'bdAiFab';
  fab.setAttribute('aria-expanded', 'false');
  fab.setAttribute('aria-controls', 'bdAiPanel');
  fab.innerHTML = `<span class="bd-ai-fab-dot" aria-hidden="true"></span><i class="bi bi-stars" aria-hidden="true"></i><span>${esc(L.fabLabel)}</span>`;
  document.body.appendChild(fab);

  // Build Panel
  const provOptionsHtml = (cfg.provinces || []).map((p) => (
    `<option value="${Number(p.id)}"${Number(p.id) === Number(cfg.defaultProvinceId || 0) ? ' selected' : ''}>${esc(p.name)}</option>`
  )).join('');

  const daysOptionsHtml = L.daysOpts.map((d) => (
    `<option value="${d.v}"${d.v === 2 ? ' selected' : ''}>${esc(d.t)}</option>`
  )).join('');

  const styleChipsHtml = L.styles.map((s) => (
    `<button type="button" class="bd-ai-chip${s.id === activeStyle ? ' active' : ''}" data-style="${esc(s.id)}">${esc(s.label)}</button>`
  )).join('');

  const panel = document.createElement('section');
  panel.id = 'bdAiPanel';
  panel.className = 'bd-ai-panel';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-modal', 'false');
  panel.setAttribute('aria-label', L.title);
  panel.innerHTML = `
    <div class="bd-ai-header">
      <div>
        <div class="bd-ai-title"><i class="bi bi-stars text-warning me-1" aria-hidden="true"></i>${esc(L.title)}</div>
        <div class="bd-ai-subtitle">${esc(L.subtitle)}</div>
      </div>
      <div class="d-flex align-items-center gap-1">
        <button type="button" class="bd-ai-icon-btn" id="bdAiToggleFilter" title="${esc(L.toggleFilter)}" aria-label="${esc(L.toggleFilter)}" aria-expanded="true">
          <i class="bi bi-sliders2" aria-hidden="true"></i>
        </button>
        <button type="button" class="bd-ai-icon-btn" id="bdAiClose" title="${esc(L.closeLabel)}" aria-label="${esc(L.closeLabel)}">
          <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
      </div>
    </div>

    <div class="bd-ai-filters" id="bdAiFilters">
      <div class="bd-ai-filter-grid">
        <div class="bd-ai-field bd-ai-field-full">
          <label for="bdAiProv">${esc(L.provLabel)}</label>
          <select id="bdAiProv">${provOptionsHtml}</select>
        </div>
        <div class="bd-ai-field">
          <label for="bdAiDays">${esc(L.daysLabel)}</label>
          <select id="bdAiDays">${daysOptionsHtml}</select>
        </div>
        <div class="bd-ai-field">
          <label for="bdAiPax">${esc(L.paxLabel)}</label>
          <input type="number" id="bdAiPax" min="1" max="20" value="2">
        </div>
        <div class="bd-ai-field bd-ai-field-full">
          <label for="bdAiBudget">${esc(L.budgetLabel)}</label>
          <input type="number" id="bdAiBudget" min="200000" step="100000" value="4000000">
        </div>
      </div>
      <div class="bd-ai-style-chips" id="bdAiStyles">${styleChipsHtml}</div>
      <div class="bd-ai-filter-actions">
        <button type="button" class="bd-ai-run-btn" id="bdAiRunFilter">
          <i class="bi bi-magic" aria-hidden="true"></i><span>${esc(L.runBtn)}</span>
        </button>
      </div>
    </div>

    <div class="bd-ai-messages" id="bdAiMessages" aria-live="polite"></div>

    <form class="bd-ai-composer" id="bdAiForm">
      <input type="text" id="bdAiInput" maxlength="400" autocomplete="off" placeholder="${esc(L.placeholder)}" aria-label="${esc(L.placeholder)}">
      <button type="submit" class="bd-ai-send-btn" aria-label="${esc(L.sendLabel)}">
        <i class="bi bi-send-fill" aria-hidden="true"></i>
      </button>
    </form>
  `;
  document.body.appendChild(panel);

  const elFilters = document.getElementById('bdAiFilters');
  const elToggleFilter = document.getElementById('bdAiToggleFilter');
  const elClose = document.getElementById('bdAiClose');
  const elProv = document.getElementById('bdAiProv');
  const elDays = document.getElementById('bdAiDays');
  const elPax = document.getElementById('bdAiPax');
  const elBudget = document.getElementById('bdAiBudget');
  const elStyles = document.getElementById('bdAiStyles');
  const elRunFilter = document.getElementById('bdAiRunFilter');
  const elMessages = document.getElementById('bdAiMessages');
  const elForm = document.getElementById('bdAiForm');
  const elInput = document.getElementById('bdAiInput');

  function scrollBottom() {
    elMessages.scrollTop = elMessages.scrollHeight;
  }

  function appendUserMsg(text) {
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--user';
    div.textContent = text;
    elMessages.appendChild(div);
    scrollBottom();
  }

  function appendBotText(text, withQuickPrompts = false) {
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--bot';
    const p = document.createElement('div');
    p.textContent = text;
    div.appendChild(p);

    if (withQuickPrompts) {
      const wrap = document.createElement('div');
      wrap.className = 'bd-ai-quick-prompts';
      L.prompts.forEach((pr) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'bd-ai-prompt-pill';
        b.textContent = pr;
        b.addEventListener('click', () => submitRequest(pr));
        wrap.appendChild(b);
      });
      div.appendChild(wrap);
    }

    elMessages.appendChild(div);
    scrollBottom();
    return div;
  }

  function syncFiltersFromResponse(pf) {
    if (!pf) return;
    if (pf.province_id && elProv) elProv.value = String(pf.province_id);
    if (pf.days && elDays) elDays.value = String(pf.days);
    if (pf.pax_count && elPax) elPax.value = String(pf.pax_count);
    if (pf.total_budget && elBudget) elBudget.value = String(Math.round(pf.total_budget));
    if (pf.style) {
      activeStyle = pf.style;
      elStyles.querySelectorAll('.bd-ai-chip').forEach((c) => {
        c.classList.toggle('active', c.dataset.style === activeStyle);
      });
    }
  }

  function renderPlanMessage(data) {
    const plan = data.plan;
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--bot';

    const replyP = document.createElement('div');
    replyP.textContent = data.reply || '';
    div.appendChild(replyP);

    if (plan) {
      const card = document.createElement('div');
      card.className = 'bd-ai-plan-card';

      const pct = Math.min(100, Math.max(0, Number(plan.budget_percent || 0)));
      const isWarn = plan.budget_status === 'under_minimum' || plan.budget_status === 'tight';
      const br = plan.breakdown || {};
      const modeLabel = data.mode === 'kira'
        ? L.modeKira
        : (data.mode === 'gemini' ? L.modeGemini : (data.mode === 'openai_compat' ? L.modeCompat : L.modePhp));

      const daysHtml = (plan.days_list || []).map((day) => {
        const actsHtml = (day.activities || []).map((a) => {
          const titlePart = a.location_id
            ? `<a class="bd-ai-act-link" href="location_detail.php?id=${Number(a.location_id)}">${esc(a.title)}</a>`
            : `<span>${esc(a.title)}</span>`;
          return `
            <div class="bd-ai-act-row">
              <div><span class="bd-ai-act-time">${esc(a.start_time)}</span>${titlePart}</div>
              <span class="bd-ai-act-cost">${esc(fmtVnd(a.estimated_cost))}</span>
            </div>
          `;
        }).join('');
        return `<div><div class="bd-ai-day-title">${esc(day.title)}</div>${actsHtml}</div>`;
      }).join('');

      card.innerHTML = `
        <div class="bd-ai-plan-head">
          <strong>${esc(plan.title)}</strong>
          <span class="bd-ai-mode-badge">${esc(modeLabel)}</span>
        </div>
        <div class="bd-ai-budget-box">
          <div class="bd-ai-budget-row">
            <span>${esc(L.estLabel)}: ${esc(fmtVnd(plan.estimated_total))}</span>
            <span>${esc(L.capLabel)}: ${esc(fmtVnd(plan.total_budget))}</span>
          </div>
          <div class="bd-ai-bar"><div class="bd-ai-bar-fill${isWarn ? ' is-warn' : ''}" style="width:${pct}%"></div></div>
          <div class="bd-ai-breakdown">
            <span>${esc(L.stay)}: <strong>${esc(fmtVnd(br.stay || 0))}</strong></span>
            <span>${esc(L.food)}: <strong>${esc(fmtVnd(br.food || 0))}</strong></span>
            <span>${esc(L.sights)}: <strong>${esc(fmtVnd(br.attractions || 0))}</strong></span>
            <span>${esc(L.transport)}: <strong>${esc(fmtVnd(br.transport || 0))}</strong></span>
          </div>
          ${plan.budget_note ? `<div class="bd-ai-budget-note">${esc(plan.budget_note)}</div>` : ''}
        </div>
        <div class="bd-ai-days">${daysHtml}</div>
        <div class="bd-ai-plan-foot">
          <button type="button" class="bd-ai-save-btn" data-plan-token="${esc(data.plan_token)}">
            <i class="bi bi-bookmark-check-fill" aria-hidden="true"></i>
            <span>${esc(data.is_logged_in ? L.saveBtn : L.saveLoginBtn)}</span>
          </button>
        </div>
      `;

      const saveBtn = card.querySelector('.bd-ai-save-btn');
      saveBtn.addEventListener('click', () => handleSavePlan(data.plan_token, saveBtn));
      div.appendChild(card);
    }

    elMessages.appendChild(div);
    scrollBottom();
  }

  async function handleSavePlan(planToken, btn) {
    if (!planToken || btn.disabled) return;
    btn.disabled = true;
    const origSpan = btn.querySelector('span');
    const origText = origSpan ? origSpan.textContent : '';
    if (origSpan) origSpan.textContent = L.saving;

    try {
      const fd = new FormData();
      fd.append('csrf_token', cfg.csrfToken || '');
      fd.append('plan_token', planToken);

      const res = await fetch('api/ai_save_trip.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd,
      });
      const data = await res.json();
      if (data.require_login && data.login_url) {
        window.location.href = data.login_url;
        return;
      }
      if (data.ok && data.redirect_url) {
        window.location.href = data.redirect_url;
        return;
      }
      if (window.showBacDuToast) {
        window.showBacDuToast('danger', esc(data.message || L.errGeneric));
      }
    } catch (e) {
      if (window.showBacDuToast) {
        window.showBacDuToast('danger', esc(L.errGeneric));
      }
    } finally {
      btn.disabled = false;
      if (origSpan) origSpan.textContent = origText;
    }
  }

  async function submitRequest(customMessage) {
    if (isBusy) return;
    isBusy = true;

    const msg = (customMessage !== undefined ? customMessage : elInput.value).trim();
    if (customMessage === undefined) elInput.value = '';

    const provText = elProv.options[elProv.selectedIndex] ? elProv.options[elProv.selectedIndex].text : '';
    const displayUser = msg || `${provText} · ${elDays.value} ${isEn() ? 'days' : 'ngày'} · ${elPax.value} ${isEn() ? 'travelers' : 'người'} · ${fmtVnd(elBudget.value)}`;
    appendUserMsg(displayUser);

    const loadingEl = appendBotText(L.thinking, false);

    try {
      const fd = new FormData();
      fd.append('csrf_token', cfg.csrfToken || '');
      fd.append('message', msg);
      fd.append('province_id', elProv.value || '0');
      fd.append('days', elDays.value || '2');
      fd.append('pax_count', elPax.value || '2');
      fd.append('total_budget', elBudget.value || '4000000');
      fd.append('style', activeStyle);

      const res = await fetch('api/ai_chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd,
      });
      const data = await res.json();
      loadingEl.remove();

      if (!data.ok) {
        appendBotText(data.message || L.errGeneric, false);
        return;
      }
      syncFiltersFromResponse(data.parsed_filters);
      renderPlanMessage(data);
    } catch (e) {
      loadingEl.remove();
      appendBotText(L.errGeneric, false);
    } finally {
      isBusy = false;
    }
  }

  function openPanel(opts = {}) {
    if (opts.provinceId && elProv) elProv.value = String(opts.provinceId);
    if (opts.days && elDays) elDays.value = String(opts.days);
    if (opts.pax && elPax) elPax.value = String(opts.pax);
    if (opts.budget && elBudget) elBudget.value = String(opts.budget);
    panel.classList.add('is-open');
    fab.setAttribute('aria-expanded', 'true');
    if (elMessages.children.length === 0) {
      appendBotText(L.welcome, true);
    }
    if (opts.autoRun) {
      submitRequest(opts.message || '');
    } else {
      elInput.focus();
    }
  }

  function closePanel() {
    panel.classList.remove('is-open');
    fab.setAttribute('aria-expanded', 'false');
  }

  fab.addEventListener('click', () => {
    if (panel.classList.contains('is-open')) closePanel();
    else openPanel();
  });
  elClose.addEventListener('click', closePanel);
  elToggleFilter.addEventListener('click', () => {
    const collapsed = elFilters.classList.toggle('is-collapsed');
    elToggleFilter.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
  });

  elStyles.querySelectorAll('.bd-ai-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      activeStyle = chip.dataset.style || 'balanced';
      elStyles.querySelectorAll('.bd-ai-chip').forEach((c) => {
        c.classList.toggle('active', c === chip);
      });
    });
  });

  elRunFilter.addEventListener('click', () => submitRequest(''));
  elForm.addEventListener('submit', (e) => {
    e.preventDefault();
    submitRequest();
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && panel.classList.contains('is-open')) {
      closePanel();
    }
  });

  window.BacDuAI = { open: openPanel, close: closePanel };
})();
