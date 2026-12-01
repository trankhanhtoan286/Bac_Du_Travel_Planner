/**
 * BẮC DU TRAVEL ASSISTANT — MULTI-TURN Q&A + BUDGET ITINERARY PLANNER
 * - Bilingual (Vietnamese / English via document.documentElement.lang)
 * - Mandatory Login Gate for guests with safe redirect return
 * - Per-user sessionStorage persistence for chat history and 5 trip filters
 * - Strict DOM XSS protection (textContent / escaped HTML only)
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

  const userName = String(cfg.userName || '').trim();
  const userId = Math.max(0, Number(cfg.userId || 0));
  const STORAGE_KEY = userId > 0 ? `bacdu_ai_hist_u${userId}_${isEn() ? 'en' : 'vi'}` : '';
  const MAX_TURNS = 16;

  const L = isEn() ? {
    fabLabel: 'Bac Du Assistant',
    title: 'Bac Du Assistant',
    subtitle: 'Tips · Budget · Dates · Group',
    toggleFilter: 'Toggle trip filters',
    resetLabel: 'New conversation',
    closeLabel: 'Close Bac Du Assistant',
    provLabel: '01 · Destination',
    dateLabel: '02 · Departure Date',
    daysLabel: '03 · Duration',
    paxLabel: '04 · Travelers',
    budgetLabel: '05 · Max Budget (VND)',
    runBtn: 'Build Budget Itinerary',
    placeholder: 'Ask about seasons, food, or plan a trip…',
    sendLabel: 'Send message',
    welcome: userName
      ? `Hi ${userName}! Planning a trip up North? Ask about seasons, weather, or local eats, or pick your filters above for a budget-friendly itinerary.`
      : 'Hi there! Planning a trip up North? Ask about seasons, weather, or local eats, or pick your filters above for a budget-friendly itinerary.',
    prompts: [
      'What is worth seeing in Ha Giang in October?',
      '4 travelers to Moc Chau 2D1N, 5M VND, cloud hunting',
      '2 travelers to Ninh Binh 2D1N, 3.5M VND, local food',
    ],
    refineChips: [
      { label: 'Cheaper stay', msg: 'Change to a cheaper stay' },
      { label: '+1 Day', msg: 'Add 1 day' },
      { label: 'More local eats', msg: 'Prioritize local food spots' },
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
    saving: 'Saving itinerary…',
    thinkingAria: 'Bac Du Assistant is typing…',
    errGeneric: 'Could not reach Bac Du Assistant right now. Please try again in a moment.',
    updatedTag: 'Updated',
    gateTitle: 'Sign in to chat with Bac Du Assistant',
    gateDesc: 'Your account keeps your conversation ready across pages and saves custom itineraries straight to My Trips.',
    gatePerks: [
      '12-month seasonal tips, weather, and local eats',
      'Custom itineraries matched to your budget, dates, and group',
      '1-click save straight to My Trips',
    ],
    gateLoginBtn: 'Sign In',
    gateRegisterBtn: 'Create Free Account',
  } : {
    fabLabel: 'Trợ lý Bắc Du',
    title: 'Trợ lý Bắc Du',
    subtitle: 'Hỏi đáp · Ngân sách · Thời gian · Số người',
    toggleFilter: 'Ẩn hoặc hiện bộ lọc chuyến đi',
    resetLabel: 'Hội thoại mới',
    closeLabel: 'Đóng Trợ lý Bắc Du',
    provLabel: '01 · Điểm đến miền Bắc',
    dateLabel: '02 · Ngày khởi hành',
    daysLabel: '03 · Thời gian',
    paxLabel: '04 · Số người',
    budgetLabel: '05 · Ngân sách tối đa (VNĐ)',
    runBtn: 'Lên lịch trình theo bộ lọc',
    placeholder: 'Hỏi mùa đẹp, món ngon hoặc nhập yêu cầu đi chơi…',
    sendLabel: 'Gửi tin nhắn',
    welcome: userName
      ? `Chào ${userName}! Bạn đang ấp ủ chuyến đi miền Bắc nào rồi? Cứ hỏi mình chuyện mùa đẹp, món ngon hoặc chọn nhanh bộ lọc phía trên để lên lịch vừa túi tiền nhé.`
      : 'Chào bạn! Bạn đang ấp ủ chuyến đi miền Bắc nào rồi? Cứ hỏi mình chuyện mùa đẹp, món ngon hoặc chọn nhanh bộ lọc phía trên để lên lịch vừa túi tiền nhé.',
    prompts: [
      'Tháng 10 đi Hà Giang có gì đẹp?',
      '4 người đi Mộc Châu 2N1Đ tầm 5 triệu, săn mây',
      '2 người đi Ninh Bình 2N1Đ tầm 3.5 triệu, ăn ngon',
    ],
    refineChips: [
      { label: 'Đổi chỗ ở mềm giá hơn', msg: 'Đổi homestay rẻ hơn để tiết kiệm' },
      { label: '+1 ngày', msg: 'Thêm 1 ngày' },
      { label: 'Thêm quán ngon địa phương', msg: 'Ưu tiên ẩm thực đặc sản địa phương' },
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
    saveBtn: 'Lưu vào Chuyến đi của tôi',
    saving: 'Đang lưu chuyến đi…',
    thinkingAria: 'Trợ lý Bắc Du đang soạn câu trả lời…',
    errGeneric: 'Hiện chưa kết nối được với Trợ lý Bắc Du. Bạn thử gửi lại sau vài giây nhé.',
    updatedTag: 'Đã cập nhật',
    gateTitle: 'Đăng nhập để trò chuyện cùng Trợ lý Bắc Du',
    gateDesc: 'Tài khoản giúp giữ lại mạch trò chuyện khi bạn chuyển trang và lưu nhanh lịch trình vào sổ tay chuyến đi.',
    gatePerks: [
      'Gợi ý mùa đẹp, thời tiết và món ngon đủ 12 tháng',
      'Lên lịch trình theo ngân sách, thời gian và số người',
      'Lưu nhanh 1 chạm vào Chuyến đi của tôi',
    ],
    gateLoginBtn: 'Đăng nhập ngay',
    gateRegisterBtn: 'Tạo tài khoản miễn phí',
  };

  let activeStyle = 'balanced';
  let isBusy = false;
  let sessionExpired = false;
  let hasRestored = false;
  let savedTurns = [];

  const isAuthenticated = () => Boolean(cfg.isLoggedIn) && !sessionExpired;

  // Floating Launcher Button
  const fab = document.createElement('button');
  fab.type = 'button';
  fab.className = 'bd-ai-fab';
  fab.id = 'bdAiFab';
  fab.setAttribute('aria-expanded', 'false');
  fab.setAttribute('aria-controls', 'bdAiPanel');
  const lockIconHtml = !cfg.isLoggedIn
    ? '<i class="bi bi-lock-fill bd-ai-fab-lock" aria-hidden="true"></i>'
    : '';
  fab.innerHTML = `<span class="bd-ai-fab-dot" aria-hidden="true"></span><i class="bi bi-stars" aria-hidden="true"></i><span>${esc(L.fabLabel)}</span>${lockIconHtml}`;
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
          <select id="bdAiProv" name="province_id">${provOptionsHtml}</select>
        </div>
        <div class="bd-ai-field">
          <label for="bdAiStartDate">${esc(L.dateLabel)}</label>
          <input type="date" id="bdAiStartDate" name="start_date" autocomplete="off" value="${esc(nextSaturdayIso())}">
        </div>
        <div class="bd-ai-field">
          <label for="bdAiDays">${esc(L.daysLabel)}</label>
          <select id="bdAiDays" name="days">${daysOptionsHtml}</select>
        </div>
        <div class="bd-ai-field">
          <label for="bdAiPax">${esc(L.paxLabel)}</label>
          <input type="number" id="bdAiPax" name="pax_count" inputmode="numeric" autocomplete="off" min="1" max="20" value="2">
        </div>
        <div class="bd-ai-field">
          <label for="bdAiBudget">${esc(L.budgetLabel)}</label>
          <input type="number" id="bdAiBudget" name="total_budget" inputmode="numeric" autocomplete="off" min="200000" step="100000" value="4000000">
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
      <input type="text" id="bdAiInput" name="message" maxlength="500" autocomplete="off" placeholder="${esc(L.placeholder)}" aria-label="${esc(L.placeholder)}">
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

  function readStorage() {
    if (!STORAGE_KEY || !isAuthenticated()) return null;
    try {
      const raw = window.sessionStorage.getItem(STORAGE_KEY);
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' ? parsed : null;
    } catch (e) {
      return null;
    }
  }

  function writeStorage() {
    if (!STORAGE_KEY || !isAuthenticated()) return;
    try {
      const payload = {
        turns: savedTurns.slice(-MAX_TURNS),
        filters: {
          prov: elProv ? elProv.value : '',
          startDate: elStartDate ? elStartDate.value : '',
          days: elDays ? elDays.value : '2',
          pax: elPax ? elPax.value : '2',
          budget: elBudget ? elBudget.value : '4000000',
          style: activeStyle,
        },
      };
      window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(payload));
    } catch (e) {
      // ignore quota or privacy mode errors
    }
  }

  function clearStorage() {
    savedTurns = [];
    if (!STORAGE_KEY) return;
    try {
      window.sessionStorage.removeItem(STORAGE_KEY);
    } catch (e) {
      // ignore storage errors
    }
  }

  function pushTurn(kind, payload) {
    if (!isAuthenticated()) return;
    savedTurns.push({ kind, payload });
    if (savedTurns.length > MAX_TURNS) {
      savedTurns = savedTurns.slice(-MAX_TURNS);
    }
    writeStorage();
  }

  function applyStyleSelection(styleId) {
    const valid = L.styles.some((s) => s.id === styleId);
    activeStyle = valid ? styleId : 'balanced';
    elStyles.querySelectorAll('.bd-ai-chip').forEach((c) => {
      c.classList.toggle('active', c.dataset.style === activeStyle);
    });
  }

  function setGuestUiHidden(isHidden) {
    if (elFilters) elFilters.hidden = isHidden;
    if (elForm) elForm.hidden = isHidden;
    if (elReset) elReset.hidden = isHidden;
    if (elToggleFilter) elToggleFilter.hidden = isHidden;
  }

  function renderLoginGate() {
    setGuestUiHidden(true);
    elMessages.innerHTML = '';

    const redirectParam = encodeURIComponent(cfg.currentUrl || 'index.php');
    const loginHref = `auth.php?tab=login&redirect=${redirectParam}`;
    const registerHref = `auth.php?tab=register&redirect=${redirectParam}`;

    const perksHtml = L.gatePerks.map((item) => (
      `<li><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span>${esc(item)}</span></li>`
    )).join('');

    const gate = document.createElement('div');
    gate.className = 'bd-ai-login-gate';
    gate.innerHTML = `
      <div class="bd-ai-gate-icon" aria-hidden="true">
        <i class="bi bi-compass-fill"></i>
      </div>
      <h3 class="bd-ai-gate-title">${esc(L.gateTitle)}</h3>
      <p class="bd-ai-gate-desc">${esc(L.gateDesc)}</p>
      <ul class="bd-ai-gate-list">${perksHtml}</ul>
      <div class="bd-ai-gate-actions">
        <a class="bd-ai-gate-btn bd-ai-gate-btn--primary" href="${esc(loginHref)}">
          <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>
          <span>${esc(L.gateLoginBtn)}</span>
        </a>
        <a class="bd-ai-gate-btn bd-ai-gate-btn--secondary" href="${esc(registerHref)}">
          <i class="bi bi-person-plus" aria-hidden="true"></i>
          <span>${esc(L.gateRegisterBtn)}</span>
        </a>
      </div>
    `;

    elMessages.appendChild(gate);
    scrollBottom();
  }

  function appendUserMsg(text, persist = true) {
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--user';
    div.textContent = text;
    elMessages.appendChild(div);
    scrollBottom();
    if (persist) pushTurn('user', String(text || ''));
  }

  function appendBotText(text, withQuickPrompts = false, persist = false) {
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
    if (persist) pushTurn('text', String(text || ''));
    return div;
  }

  function appendTypingIndicator() {
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--bot bd-ai-typing';
    div.setAttribute('role', 'status');
    div.setAttribute('aria-label', L.thinkingAria);
    div.innerHTML = `<span class="bd-ai-typing-dot" aria-hidden="true"></span><span class="bd-ai-typing-dot" aria-hidden="true"></span><span class="bd-ai-typing-dot" aria-hidden="true"></span><span class="visually-hidden">${esc(L.thinkingAria)}</span>`;
    elMessages.appendChild(div);
    scrollBottom();
    return div;
  }

  function syncFiltersFromResponse(pf) {
    if (!pf) return;
    if (pf.province_id && elProv) {
      const hasOpt = Array.from(elProv.options).some((o) => o.value === String(pf.province_id));
      if (hasOpt) elProv.value = String(pf.province_id);
    }
    if (pf.start_date && elStartDate) elStartDate.value = String(pf.start_date);
    if (pf.days && elDays) elDays.value = String(pf.days);
    if (pf.pax_count && elPax) elPax.value = String(pf.pax_count);
    if (pf.total_budget && elBudget) elBudget.value = String(Math.round(pf.total_budget));
    if (pf.style) applyStyleSelection(pf.style);
    writeStorage();
  }

  function renderQaMessage(data, persist = true) {
    const div = document.createElement('div');
    div.className = 'bd-ai-msg bd-ai-msg--bot';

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
        if (elProv) {
          elProv.value = String(data.suggested_province);
          writeStorage();
        }
        submitRequest('', true);
      });
      div.appendChild(cta);
    }

    elMessages.appendChild(div);
    scrollBottom();

    if (persist) {
      pushTurn('qa', {
        reply: data.reply || '',
        related_locations: Array.isArray(data.related_locations) ? data.related_locations : [],
        suggested_province: Number(data.suggested_province || 0),
      });
    }
  }

  function renderPlanMessage(data, persist = true) {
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
      const statusBadgeHtml = data.intent === 'modify'
        ? `<span class="bd-ai-status-badge">${esc(L.updatedTag)}</span>`
        : '';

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
          ${statusBadgeHtml}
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
            <span>${esc(L.saveBtn)}</span>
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

    if (persist) {
      pushTurn('plan', {
        reply: data.reply || '',
        intent: data.intent || 'plan',
        plan: plan || null,
        plan_token: data.plan_token || '',
      });
    }
  }

  function restoreFromSession(opts = {}) {
    if (hasRestored || !isAuthenticated()) return;
    hasRestored = true;
    setGuestUiHidden(false);

    const saved = readStorage();
    if (saved && saved.filters) {
      const f = saved.filters;
      if (!opts.provinceId && f.prov && elProv) {
        const hasOpt = Array.from(elProv.options).some((o) => o.value === String(f.prov));
        if (hasOpt) elProv.value = String(f.prov);
      }
      if (!opts.startDate && f.startDate && elStartDate) elStartDate.value = String(f.startDate);
      if (!opts.days && f.days && elDays) elDays.value = String(f.days);
      if (!opts.pax && f.pax && elPax) elPax.value = String(f.pax);
      if (!opts.budget && f.budget && elBudget) elBudget.value = String(f.budget);
      if (f.style) applyStyleSelection(f.style);
    }

    const turns = saved && Array.isArray(saved.turns) ? saved.turns.slice(-MAX_TURNS) : [];
    savedTurns = turns;

    elMessages.innerHTML = '';
    appendBotText(L.welcome, turns.length === 0, false);

    turns.forEach((turn) => {
      if (!turn || typeof turn !== 'object') return;
      if (turn.kind === 'user') {
        appendUserMsg(String(turn.payload || ''), false);
      } else if (turn.kind === 'qa' && turn.payload) {
        renderQaMessage(turn.payload, false);
      } else if (turn.kind === 'plan' && turn.payload) {
        renderPlanMessage(turn.payload, false);
      } else if (turn.kind === 'text') {
        appendBotText(String(turn.payload || ''), false, false);
      }
    });
  }

  async function handleSavePlan(planToken, btn) {
    if (!isAuthenticated()) {
      renderLoginGate();
      return;
    }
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
      let data = null;
      try {
        data = await res.json();
      } catch (parseErr) {
        data = null;
      }

      if (res.status === 401 || (data && data.require_login)) {
        sessionExpired = true;
        if (data && data.login_url) {
          window.location.href = data.login_url;
        } else {
          renderLoginGate();
        }
        return;
      }
      if (data && data.ok && data.redirect_url) {
        window.location.href = data.redirect_url;
        return;
      }
      if (window.showBacDuToast) {
        window.showBacDuToast('danger', esc((data && data.message) || L.errGeneric));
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
    if (isBusy || !isAuthenticated()) return;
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
    clearStorage();
    elMessages.innerHTML = '';
    appendBotText(L.welcome, true, false);
  }

  async function submitRequest(customMessage, forcePlan = false) {
    if (!isAuthenticated()) {
      renderLoginGate();
      return;
    }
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
    appendUserMsg(displayUser, true);

    const typingEl = appendTypingIndicator();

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
      let data = null;
      try {
        data = await res.json();
      } catch (parseErr) {
        data = null;
      }
      typingEl.remove();

      if (res.status === 401 || (data && data.require_login)) {
        sessionExpired = true;
        renderLoginGate();
        return;
      }

      if (!data || !data.ok) {
        appendBotText((data && data.message) || L.errGeneric, false, true);
        return;
      }

      if (data.intent === 'qa') {
        renderQaMessage(data, true);
      } else {
        syncFiltersFromResponse(data.parsed_filters);
        renderPlanMessage(data, true);
      }
    } catch (e) {
      typingEl.remove();
      appendBotText(L.errGeneric, false, true);
    } finally {
      isBusy = false;
    }
  }

  function openPanel(opts = {}) {
    panel.classList.add('is-open');
    fab.setAttribute('aria-expanded', 'true');

    if (!isAuthenticated()) {
      renderLoginGate();
      const loginLink = elMessages.querySelector('.bd-ai-gate-btn--primary');
      if (loginLink) loginLink.focus();
      return;
    }

    restoreFromSession(opts);

    if (opts.provinceId && elProv) elProv.value = String(opts.provinceId);
    if (opts.startDate && elStartDate) elStartDate.value = String(opts.startDate);
    if (opts.days && elDays) elDays.value = String(opts.days);
    if (opts.pax && elPax) elPax.value = String(opts.pax);
    if (opts.budget && elBudget) elBudget.value = String(opts.budget);
    if (opts.provinceId || opts.startDate || opts.days || opts.pax || opts.budget) {
      writeStorage();
    }

    if (elMessages.children.length === 0) {
      appendBotText(L.welcome, true, false);
    }

    if (opts.autoRun) {
      submitRequest(opts.message || '', true);
    } else {
      elInput.focus();
    }
  }

  function closePanel() {
    const focusWasInside = panel.contains(document.activeElement);
    panel.classList.remove('is-open');
    fab.setAttribute('aria-expanded', 'false');
    if (focusWasInside) fab.focus();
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

  [elProv, elStartDate, elDays, elPax, elBudget].forEach((ctrl) => {
    if (!ctrl) return;
    ctrl.addEventListener('change', () => writeStorage());
  });

  elStyles.querySelectorAll('.bd-ai-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      applyStyleSelection(chip.dataset.style || 'balanced');
      writeStorage();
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
