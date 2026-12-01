/**
 * BẮC DU AI TRAVEL ASSISTANT v2 — MULTI-TURN Q&A + 5-CONSTRAINT PLANNER + REFINE CHIPS
 * - Bilingual (Vietnamese / American English via document.documentElement.lang)
 * - Smart Intent Routing: Free Q&A (grounded in DB) vs New Budget Plan vs Multi-Turn Plan Edits
 * - 2-way sync across 5 constraints (Destination, Departure Date, Days, Pax, Max Budget + Style)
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

  // Compute upcoming Saturday as default departure date (YYYY-MM-DD)
  const nextSaturdayIso = () => {
    const d = new Date();
    const diff = (6 - d.getDay() + 7) % 7 || 7;
    d.setDate(d.getDate() + diff);
    return d.toISOString().slice(0, 10);
  };

  const L = isEn() ? {
    fabLabel: 'AI Trip Planner',
    title: 'Bac Du AI Assistant',
    subtitle: 'Q&A · Budget · Dates · Group',
    toggleFilter: 'Toggle Trip Filters',
    resetLabel: 'New Conversation',
    closeLabel: 'Close AI Assistant',
    provLabel: '01 · Destination',
    dateLabel: '02 · Departure Date',
    daysLabel: '03 · Duration',
    paxLabel: '04 · Travelers',
    budgetLabel: '05 · Max Budget (VND)',
    runBtn: 'Build Budget Itinerary',
    placeholder: 'Ask anything or plan (e.g., 4 people Moc Chau 2D1N 5M)...',
    sendLabel: 'Send message',
    welcome: 'Hi! Ask me about Northern Vietnam seasons, weather, or food — OR pick your constraints above to generate a budget-checked itinerary you can refine across turns.',
    prompts: [
      'What blooms in Ha Giang in October?',
      '4 people to Moc Chau 2D1N, 5M VND, cloud hunting',
      '2 people Ninh Binh 2D1N, 3.5M VND, foodie',
    ],
    refineChips: [
      { label: 'Cheaper stay', msg: 'Change to a cheaper stay' },
      { label: '+1 Day', msg: 'Add 1 day' },
      { label: 'More foodie', msg: 'Prioritize local foodie spots' },
    ],
    qaPlanBtn: 'Build itinerary for this region',
    styles: [
      { id: 'balanced', label: 'Balanced' },
      { id: 'cloud', label: 'Cloud & Nature' },
      { id: 'food', label: 'Foodie' },
      { id: 'relax', label: 'Relax' },
      { id: 'budget', label: 'Budget' },
    ],
    daysOpts: [
      { v: 1, t: '1 Day' },
      { v: 2, t: '2D1N' },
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
    thinking: 'Thinking & checking catalog data...',
    errGeneric: 'Unable to reach AI assistant right now. Please try again.',
    modeKira: 'Kira AI + DB',
    modeGemini: 'Gemini AI + DB',
    modeCompat: 'AI + DB',
    modePhp: 'Smart DB Engine',
    updatedTag: 'Updated',
  } : {
    fabLabel: 'Trợ lý AI Lập lịch',
    title: 'Trợ lý Bắc Du AI',
    subtitle: 'Hỏi đáp · Ngân sách · Ngày · Số người',
    toggleFilter: 'Ẩn / Hiện bộ lọc 5 ràng buộc',
    resetLabel: 'Hội thoại mới',
    closeLabel: 'Đóng Trợ lý AI',
    provLabel: '01 · Điểm đến miền Bắc',
    dateLabel: '02 · Ngày khởi hành',
    daysLabel: '03 · Thời gian',
    paxLabel: '04 · Số người',
    budgetLabel: '05 · Ngân sách tối đa (VNĐ)',
    runBtn: 'Gợi ý lịch trình theo bộ lọc',
    placeholder: 'Hỏi tự do hoặc lập lịch (VD: Tháng 10 Hà Giang có gì đẹp?)...',
    sendLabel: 'Gửi yêu cầu',
    welcome: 'Chào bạn! Bạn có thể hỏi đáp tự do về thời tiết, mùa hoa, quán ngon miền Bắc — hoặc chọn bộ lọc phía trên để mình xếp lịch trình chuẩn ngân sách và chỉnh sửa tiếp qua hội thoại.',
    prompts: [
      'Tháng 10 Hà Giang có gì đẹp?',
      '4 người đi Mộc Châu 2N1Đ ngân sách 5 triệu, săn mây',
      '2 người đi Ninh Bình 2N1Đ tầm 3.5 triệu, thích ẩm thực',
    ],
    refineChips: [
      { label: 'Đổi chỗ ở rẻ hơn', msg: 'Đổi homestay rẻ hơn để tiết kiệm' },
      { label: '+1 ngày', msg: 'Thêm 1 ngày' },
      { label: 'Ưu tiên ẩm thực', msg: 'Ưu tiên ẩm thực đặc sản địa phương' },
    ],
    qaPlanBtn: 'Lập lịch trình cho khu vực này',
    styles: [
      { id: 'balanced', label: 'Cân bằng' },
      { id: 'cloud', label: 'Săn mây' },
      { id: 'food', label: 'Ẩm thực' },
      { id: 'relax', label: 'Nghỉ dưỡng' },
      { id: 'budget', label: 'Tiết kiệm' },
    ],
    daysOpts: [
      { v: 1, t: '1 Ngày' },
      { v: 2, t: '2N1Đ' },
      { v: 3, t: '3N2Đ' },
      { v: 4, t: '4N3Đ' },
      { v: 5, t: '5N4Đ' },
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
    thinking: 'Đang tra cứu dữ liệu thực địa & cân đối chi phí...',
    errGeneric: 'Không thể kết nối Trợ lý AI lúc này. Vui lòng thử lại.',
    modeKira: 'Kira AI + CSDL',
    modeGemini: 'Gemini AI + CSDL',
    modeCompat: 'AI + CSDL',
    modePhp: 'Smart Planner CSDL',
    updatedTag: 'Đã cập nhật',
  };

  let activeStyle = 'balanced';
  let isBusy = false;

  const getModeLabel = (mode) => (
    mode === 'kira' ? L.modeKira : (mode === 'gemini' ? L.modeGemini : (mode === 'openai_compat' ? L.modeCompat : L.modePhp))
  );

  // Floating Launcher Button
  const fab = document.createElement('button');
  fab.type = 'button';
  fab.className = 'bd-ai-fab';
  fab.id = 'bdAiFab';
  fab.setAttribute('aria-expanded', 'false');
  fab.setAttribute('aria-controls', 'bdAiPanel');
  fab.innerHTML = `<span class="bd-ai-fab-dot" aria-hidden="true"></span><i class="bi bi-stars" aria-hidden="true"></i><span>${esc(L.fabLabel)}</span>`;
  document.body.appendChild(fab);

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
        <button type="button" class="bd-ai-icon-btn" id="bdAiReset" title="${esc(L.resetLabel)}" aria-label="${esc(L.resetLabel)}">
          <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
        </button>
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
          <label for="bdAiStartDate">${esc(L.dateLabel)}</label>
          <input type="date" id="bdAiStartDate" value="${esc(nextSaturdayIso())}">
        </div>
        <div class="bd-ai-field">
          <label for="bdAiDays">${esc(L.daysLabel)}</label>
          <select id="bdAiDays">${daysOptionsHtml}</select>
        </div>
        <div class="bd-ai-field">
          <label for="bdAiPax">${esc(L.paxLabel)}</label>
          <input type="number" id="bdAiPax" min="1" max="20" value="2">
        </div>
        <div class="bd-ai-field">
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
      <input type="text" id="bdAiInput" maxlength="500" autocomplete="off" placeholder="${esc(L.placeholder)}" aria-label="${esc(L.placeholder)}">
      <button type="submit" class="bd-ai-send-btn" aria-label="${esc(L.sendLabel)}">
        <i class="bi bi-send-fill" aria-hidden="true"></i>
      </button>
    </form>
  `;
  document.body.appendChild(panel);

  const elFilters = document.getElementById('bdAiFilters');
  const elReset = document.getElementById('bdAiReset');
  const elToggleFilter = document.getElementById('bdAiToggleFilter');
  const elClose = document.getElementById('bdAiClose');
  const elProv = document.getElementById('bdAiProv');
  const elStartDate = document.getElementById('bdAiStartDate');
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
        b.addEventListener('click', () => submitRequest(pr, false));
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
    if (pf.start_date && elStartDate) elStartDate.value = String(pf.start_date);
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

  function renderQaMessage(data) {
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--bot';

    const meta = document.createElement('div');
    meta.className = 'bd-ai-qa-meta';
    meta.innerHTML = `<span class="bd-ai-mode-badge" style="background:#0f261d;color:#fbbf24;">${esc(getModeLabel(data.mode))}</span>`;
    div.appendChild(meta);

    const p = document.createElement('div');
    p.textContent = data.reply || '';
    div.appendChild(p);

    if (Array.isArray(data.related_locations) && data.related_locations.length > 0) {
      const placesWrap = document.createElement('div');
      placesWrap.className = 'bd-ai-qa-places';
      data.related_locations.forEach((loc) => {
        const a = document.createElement('a');
        a.className = 'bd-ai-place-pill';
        a.href = `location_detail.php?id=${Number(loc.id)}`;
        a.innerHTML = `<i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span>${esc(loc.name)}</span>`;
        placesWrap.appendChild(a);
      });
      div.appendChild(placesWrap);
    }

    if (data.suggested_province && Number(data.suggested_province) > 0) {
      const cta = document.createElement('button');
      cta.type = 'button';
      cta.className = 'bd-ai-qa-plan-cta';
      cta.innerHTML = `<i class="bi bi-magic" aria-hidden="true"></i><span>${esc(L.qaPlanBtn)}</span>`;
      cta.addEventListener('click', () => {
        if (elProv) elProv.value = String(data.suggested_province);
        submitRequest('', true);
      });
      div.appendChild(cta);
    }

    elMessages.appendChild(div);
    scrollBottom();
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
      const modeLabel = getModeLabel(data.mode);
      const badgeExtra = data.intent === 'modify' ? ` · ${L.updatedTag}` : '';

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
          <span class="bd-ai-mode-badge">${esc(modeLabel + badgeExtra)}</span>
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

      // Multi-turn quick refinement chips
      const refineRow = document.createElement('div');
      refineRow.className = 'bd-ai-refine-row';
      L.refineChips.forEach((rc) => {
        const cb = document.createElement('button');
        cb.type = 'button';
        cb.className = 'bd-ai-refine-chip';
        cb.textContent = rc.label;
        cb.addEventListener('click', () => submitRequest(rc.msg, false));
        refineRow.appendChild(cb);
      });
      div.appendChild(refineRow);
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

  async function resetConversation() {
    if (isBusy) return;
    try {
      const fd = new FormData();
      fd.append('csrf_token', cfg.csrfToken || '');
      fd.append('action', 'reset');
      await fetch('api/ai_chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd,
      });
    } catch (e) {
      // ignore network error on reset
    }
    elMessages.innerHTML = '';
    appendBotText(L.welcome, true);
  }

  async function submitRequest(customMessage, forcePlan = false) {
    if (isBusy) return;
    isBusy = true;

    const msg = (customMessage !== undefined ? customMessage : elInput.value).trim();
    if (customMessage === undefined) elInput.value = '';

    if (msg === '' && !forcePlan) {
      isBusy = false;
      return;
    }

    const provText = elProv.options[elProv.selectedIndex] ? elProv.options[elProv.selectedIndex].text : '';
    const displayUser = msg || `${provText} · ${elStartDate.value || ''} · ${elDays.value} ${isEn() ? 'days' : 'ngày'} · ${elPax.value} ${isEn() ? 'travelers' : 'người'} · ${fmtVnd(elBudget.value)}`;
    appendUserMsg(displayUser);

    const loadingEl = appendBotText(L.thinking, false);

    try {
      const fd = new FormData();
      fd.append('csrf_token', cfg.csrfToken || '');
      fd.append('action', 'chat');
      fd.append('force_plan', forcePlan ? '1' : '0');
      fd.append('message', msg);
      fd.append('province_id', elProv.value || '0');
      fd.append('start_date', elStartDate.value || '');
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

      if (data.intent === 'qa') {
        renderQaMessage(data);
      } else {
        syncFiltersFromResponse(data.parsed_filters);
        renderPlanMessage(data);
      }
    } catch (e) {
      loadingEl.remove();
      appendBotText(L.errGeneric, false);
    } finally {
      isBusy = false;
    }
  }

  function openPanel(opts = {}) {
    if (opts.provinceId && elProv) elProv.value = String(opts.provinceId);
    if (opts.startDate && elStartDate) elStartDate.value = String(opts.startDate);
    if (opts.days && elDays) elDays.value = String(opts.days);
    if (opts.pax && elPax) elPax.value = String(opts.pax);
    if (opts.budget && elBudget) elBudget.value = String(opts.budget);
    panel.classList.add('is-open');
    fab.setAttribute('aria-expanded', 'true');
    if (elMessages.children.length === 0) {
      appendBotText(L.welcome, true);
    }
    if (opts.autoRun) {
      submitRequest(opts.message || '', true);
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
  elReset.addEventListener('click', resetConversation);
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

  elRunFilter.addEventListener('click', () => submitRequest('', true));
  elForm.addEventListener('submit', (e) => {
    e.preventDefault();
    submitRequest(undefined, false);
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && panel.classList.contains('is-open')) {
      closePanel();
    }
  });

  window.BacDuAI = { open: openPanel, close: closePanel, reset: resetConversation };
})();
