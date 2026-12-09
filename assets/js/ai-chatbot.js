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

  const MIN_AI_BUDGET = 200000;
  const MAX_AI_BUDGET = 200000000;
  const fmtVnd = (n) => {
    const raw = Number(n);
    if (!Number.isFinite(raw) || raw <= 0) return isEn() ? 'Free' : 'Miễn phí';
    const val = Math.round(raw);
    if (val >= 1e12) {
      return isEn() ? `${(val / 1e12).toFixed(1).replace(/\.0$/, '')}T VND` : `${(val / 1e12).toFixed(1).replace('.', ',').replace(/,0$/, '')} nghìn tỷ đ`;
    }
    if (isEn()) return val.toLocaleString('en-US') + ' VND';
    return val.toLocaleString('vi-VN') + ' đ';
  };

  // Compute upcoming Saturday as default departure date in local time (YYYY-MM-DD)
  const nextSaturdayIso = () => {
    const d = new Date();
    const diff = (6 - d.getDay() + 7) % 7 || 7;
    d.setDate(d.getDate() + diff);
    const yyyy = d.getFullYear();
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const dd = String(d.getDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}`;
  };

  const userName = String(cfg.userName || '').trim();
  const userId = Math.max(0, Number(cfg.userId || 0));
  const STORAGE_KEY = userId > 0 ? `bacdu_ai_hist_u${userId}_${isEn() ? 'en' : 'vi'}` : '';
  const MAX_TURNS = 16;

  const SHORT_PROVINCES = isEn() ? {
    1: 'Moc Chau', 2: 'Ha Giang', 3: 'Sa Pa', 4: 'Ninh Binh',
    5: 'Ha Long', 6: 'Cao Bang', 7: 'Hanoi', 8: 'Pu Luong',
  } : {
    1: 'Mộc Châu', 2: 'Hà Giang', 3: 'Sa Pa', 4: 'Ninh Bình',
    5: 'Hạ Long', 6: 'Cao Bằng', 7: 'Hà Nội', 8: 'Pù Luông',
  };

  const SUBREGION_LABELS = isEn() ? {
    moc_chau: 'Moc Chau', ta_xua: 'Ta Xua', sa_pa: 'Sa Pa', y_ty: 'Y Ty',
    ha_long: 'Ha Long', co_to: 'Co To', yen_tu: 'Yen Tu',
    mai_chau: 'Mai Chau', pu_luong: 'Pu Luong',
  } : {
    moc_chau: 'Mộc Châu', ta_xua: 'Tà Xùa', sa_pa: 'Sa Pa', y_ty: 'Y Tý',
    ha_long: 'Hạ Long', co_to: 'Cô Tô', yen_tu: 'Yên Tử',
    mai_chau: 'Mai Châu', pu_luong: 'Pù Luông',
  };

  const SEASON_STARTERS = {
    1:  { pid: 1, viQ: 'Tháng 1 đi Mộc Châu có gì đẹp?', enQ: 'What is worth seeing in Moc Chau in Jan?', viP: '2 người đi Mộc Châu 2N1Đ tầm 4 triệu', enP: '2 travelers, Moc Chau 2D1N, 4M VND' },
    2:  { pid: 1, viQ: 'Tháng 2 Mộc Châu có hoa mận chưa?', enQ: 'Are plum blossoms blooming in Moc Chau in Feb?', viP: '2 người đi Mộc Châu 2N1Đ tầm 4 triệu', enP: '2 travelers, Moc Chau 2D1N, 4M VND' },
    3:  { pid: 4, viQ: 'Tháng 3 đi Ninh Bình mùa xuân đẹp không?', enQ: 'What is best in Ninh Binh in March?', viP: '2 người đi Ninh Bình 2N1Đ tầm 3.5 triệu', enP: '2 travelers, Ninh Binh 2D1N, 3.5M VND' },
    4:  { pid: 3, viQ: 'Tháng 4 đi Sa Pa có gì hay?', enQ: 'What is worth seeing in Sa Pa in April?', viP: '2 người đi Sa Pa 3N2Đ tầm 6 triệu', enP: '2 travelers, Sa Pa 3D2N, 6M VND' },
    5:  { pid: 4, viQ: 'Tháng 5 Tam Cốc lúa chín chưa?', enQ: 'Is Tam Coc golden rice ready in May?', viP: '2 người đi Ninh Bình 2N1Đ tầm 3.5 triệu', enP: '2 travelers, Ninh Binh 2D1N, 3.5M VND' },
    6:  { pid: 5, viQ: 'Tháng 6 đi Hạ Long hay Cô Tô đẹp hơn?', enQ: 'Ha Long or Co To in June?', viP: '2 người đi Hạ Long 2N1Đ tầm 5 triệu', enP: '2 travelers, Ha Long 2D1N, 5M VND' },
    7:  { pid: 5, viQ: 'Tháng 7 đi biển Hạ Long cần lưu ý gì?', enQ: 'Tips for visiting Ha Long Bay in July?', viP: '2 người đi Hạ Long 2N1Đ tầm 5 triệu', enP: '2 travelers, Ha Long 2D1N, 5M VND' },
    8:  { pid: 8, viQ: 'Tháng 8 đi Pù Luông có mát không?', enQ: 'Is Pu Luong nice and cool in August?', viP: '2 người đi Pù Luông 2N1Đ tầm 4 triệu', enP: '2 travelers, Pu Luong 2D1N, 4M VND' },
    9:  { pid: 3, viQ: 'Tháng 9 Sa Pa mùa lúa chín có gì đẹp?', enQ: 'Best golden rice spots in Sa Pa in Sep?', viP: '2 người đi Sa Pa 3N2Đ tầm 6 triệu', enP: '2 travelers, Sa Pa 3D2N, 6M VND' },
    10: { pid: 2, viQ: 'Tháng 10 đi Hà Giang có gì đẹp?', enQ: 'What is worth seeing in Ha Giang in Oct?', viP: '2 người đi Hà Giang 3N2Đ tầm 6 triệu', enP: '2 travelers, Ha Giang 3D2N, 6M VND' },
    11: { pid: 1, viQ: 'Tháng 11 săn mây Tà Xùa thế nào?', enQ: 'How is Ta Xua cloud hunting in Nov?', viP: '2 người đi Tà Xùa 2N1Đ tầm 4 triệu', enP: '2 travelers, Ta Xua 2D1N, 4M VND' },
    12: { pid: 3, viQ: 'Tháng 12 đi Sa Pa săn mây có lạnh lắm không?', enQ: 'What is Sa Pa like in December?', viP: '2 người đi Sa Pa 2N1Đ tầm 5 triệu', enP: '2 travelers, Sa Pa 2D1N, 5M VND' },
  };

  function buildStarterPrompts() {
    const curMonth = Math.min(12, Math.max(1, Number(cfg.currentMonth || (new Date().getMonth() + 1))));
    const season = SEASON_STARTERS[curMonth] || SEASON_STARTERS[10];
    const pageProvId = Number(cfg.defaultProvinceId || 0);
    const pageProvShort = pageProvId > 0 ? (SHORT_PROVINCES[pageProvId] || '') : '';

    if (isEn()) {
      const q1 = pageProvShort
        ? `What is worth seeing in ${pageProvShort} this month?`
        : season.enQ;
      const q2 = '2-day weekend getaway near Hanoi?';
      const q3 = pageProvShort
        ? `2 travelers, ${pageProvShort} 2D1N, 4.5M VND`
        : season.enP;
      return [q1, q2, q3];
    }

    const q1 = pageProvShort
      ? `${pageProvShort} tháng ${curMonth} có gì đẹp và ăn gì ngon?`
      : season.viQ;
    const q2 = 'Cuối tuần 2 ngày đi đâu gần Hà Nội?';
    const q3 = pageProvShort
      ? `2 người đi ${pageProvShort} 2N1Đ tầm 4.5 triệu`
      : season.viP;
    return [q1, q2, q3];
  }

  function buildRefineChips(plan) {
    if (!plan || typeof plan !== 'object') return [];
    const days = Math.max(1, Number(plan.days || 2));
    const nights = Math.max(0, Number(plan.nights ?? (days - 1)));
    const style = String(plan.style || 'balanced');
    const budgetStatus = String(plan.budget_status || 'ok');
    const minRec = Number(plan.min_recommended || 0);
    const chips = [];

    if ((budgetStatus === 'under_minimum' || budgetStatus === 'tight') && minRec > Number(plan.total_budget || 0)) {
      const mil = Math.max(1, Math.round((minRec / 1000000) * 10) / 10);
      chips.push(isEn()
        ? { label: `Raise budget to ${mil}M`, msg: `Increase budget to ${mil} million VND` }
        : { label: `Tăng ngân sách lên ${mil}tr`, msg: `Tăng ngân sách lên ${mil} triệu` });
    } else if (nights > 0) {
      chips.push(isEn()
        ? { label: 'Cheaper stay', msg: 'Change to a cheaper stay' }
        : { label: 'Ở tiết kiệm hơn', msg: 'Đổi homestay rẻ hơn để tiết kiệm' });
    }

    if (days < 5) {
      chips.push(isEn()
        ? { label: '+1 Day', msg: 'Add 1 day' }
        : { label: '+1 ngày', msg: 'Thêm 1 ngày' });
    } else {
      chips.push(isEn()
        ? { label: '-1 Day', msg: 'Remove 1 day' }
        : { label: 'Rút gọn -1 ngày', msg: 'Bớt 1 ngày cho gọn hơn' });
    }

    if (style !== 'food') {
      chips.push(isEn()
        ? { label: 'Foodie focus', msg: 'Prioritize local food spots' }
        : { label: 'Ưu tiên ăn ngon', msg: 'Ưu tiên ẩm thực đặc sản địa phương' });
    } else {
      chips.push(isEn()
        ? { label: 'More relaxed', msg: 'Make it a more relaxed pace' }
        : { label: 'Lịch nhẹ nhàng hơn', msg: 'Đổi sang lịch nghỉ dưỡng nhẹ nhàng hơn' });
    }

    if (chips.length < 3) {
      if (days >= 3 && !chips.some((c) => c.label.includes('-1'))) {
        chips.push(isEn()
          ? { label: '-1 Day', msg: 'Remove 1 day' }
          : { label: 'Rút gọn -1 ngày', msg: 'Bớt 1 ngày cho gọn hơn' });
      } else if (style !== 'cloud') {
        chips.push(isEn()
          ? { label: 'Nature & views', msg: 'Prioritize cloud hunting and scenic viewpoints' }
          : { label: 'Thiên nhiên & săn mây', msg: 'Ưu tiên săn mây và cảnh đẹp thiên nhiên' });
      } else {
        chips.push(isEn()
          ? { label: 'More relaxed', msg: 'Make it a more relaxed pace' }
          : { label: 'Lịch nhẹ nhàng hơn', msg: 'Đổi sang lịch nghỉ dưỡng nhẹ nhàng hơn' });
      }
    }

    return chips.slice(0, 3);
  }

  function setInteractiveDisabled(disabled) {
    panel.querySelectorAll('.bd-ai-prompt-pill, .bd-ai-refine-chip, .bd-ai-qa-plan-cta, .bd-ai-send-btn, .bd-ai-run-btn').forEach((btn) => {
      btn.disabled = disabled;
    });
  }

  const L = isEn() ? {
    fabLabel: 'Bac Du Assistant',
    title: 'Bac Du Assistant',
    subtitle: 'Tips · Budget · Dates · Group',
    toggleFilter: 'Collapse trip filters',
    toggleFilterOpen: 'Expand trip filters',
    resetLabel: 'New conversation',
    closeLabel: 'Close Bac Du Assistant',
    provLabel: '01 · Destination',
    dateLabel: '02 · Departure Date',
    daysLabel: '03 · Duration',
    paxLabel: '04 · Travelers',
    budgetLabel: '05 · Budget Cap (VND)',
    budgetMaxNote: '· Max 200M VND',
    runBtn: 'Build Budget Itinerary',
    placeholder: 'Ask seasons, food, or plan a trip…',
    sendLabel: 'Send message',
    welcome: userName
      ? `Hi ${userName}! Planning a trip up North? Ask about seasons, weather, or local eats, or open the filters above for a budget-friendly itinerary.`
      : 'Hi there! Planning a trip up North? Ask about seasons, weather, or local eats, or open the filters above for a budget-friendly itinerary.',
    prompts: buildStarterPrompts(),
    qaPlanBtn: 'Build itinerary for this region',
    qaPlanNamed: (name) => `Plan a ${name} trip`,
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
    autoCapLabel: 'Suggested Cap',
    perPersonUnit: '/ person',
    travelersUnit: 'travelers',
    roomsUnit: (r) => (r === 1 ? '1 room' : `${r} rooms`),
    nightsUnit: (n) => (n === 1 ? '1 night' : `${n} nights`),
    perRoomNight: '/room/night',
    stay: 'Stay',
    food: 'Food',
    sights: 'Tickets',
    transport: 'Transport',
    saveBtn: 'Save to My Trips (1-Click)',
    saving: 'Saving itinerary…',
    thinkingAria: 'Bac Du Assistant is typing…',
    errGeneric: 'Could not reach Bac Du Assistant right now. Please try again in a moment.',
    errTimeout: 'That request took a little too long. Please try sending it again.',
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
    toggleFilter: 'Thu gọn bộ lọc chuyến đi',
    toggleFilterOpen: 'Mở rộng bộ lọc chuyến đi',
    resetLabel: 'Hội thoại mới',
    closeLabel: 'Đóng Trợ lý Bắc Du',
    provLabel: '01 · Điểm đến miền Bắc',
    dateLabel: '02 · Ngày khởi hành',
    daysLabel: '03 · Thời gian',
    paxLabel: '04 · Số người',
    budgetLabel: '05 · Ngân sách (VNĐ)',
    budgetMaxNote: '· Tối đa 200 triệu',
    runBtn: 'Lên lịch trình theo bộ lọc',
    placeholder: 'Hỏi mùa đẹp, món ngon…',
    sendLabel: 'Gửi tin nhắn',
    welcome: userName
      ? `Chào ${userName}! Bạn đang ấp ủ chuyến đi miền Bắc nào rồi? Cứ hỏi mình chuyện mùa đẹp, món ngon hoặc mở bộ lọc phía trên để lên lịch vừa túi tiền nhé.`
      : 'Chào bạn! Bạn đang ấp ủ chuyến đi miền Bắc nào rồi? Cứ hỏi mình chuyện mùa đẹp, món ngon hoặc mở bộ lọc phía trên để lên lịch vừa túi tiền nhé.',
    prompts: buildStarterPrompts(),
    qaPlanBtn: 'Lập lịch trình cho khu vực này',
    qaPlanNamed: (name) => `Lập lịch trình ${name}`,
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
    autoCapLabel: 'Dự trù gợi ý',
    perPersonUnit: '/ người',
    travelersUnit: 'người',
    roomsUnit: (r) => `${r} phòng`,
    nightsUnit: (n) => `${n} đêm`,
    perRoomNight: '/phòng/đêm',
    stay: 'Lưu trú',
    food: 'Ăn uống',
    sights: 'Vé/Tham quan',
    transport: 'Di chuyển',
    saveBtn: 'Lưu vào Chuyến đi của tôi',
    saving: 'Đang lưu chuyến đi…',
    thinkingAria: 'Trợ lý Bắc Du đang soạn câu trả lời…',
    errGeneric: 'Hiện chưa kết nối được với Trợ lý Bắc Du. Bạn thử gửi lại sau vài giây nhé.',
    errTimeout: 'Trợ lý đang phản hồi hơi lâu. Bạn thử gửi lại giúp mình nhé.',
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
  let userEditedBudget = false;
  let budgetCappedNotice = false;
  let lastSubregion = '';
  let savedTurns = [];
  let activeAbortCtrl = null;
  let resetAborted = false;

  const isAuthenticated = () => Boolean(cfg.isLoggedIn) && !sessionExpired;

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
  panel.setAttribute('tabindex', '-1');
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
          <i class="bi bi-chevron-up bd-ai-chevron" aria-hidden="true"></i>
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
          <input type="text" id="bdAiPax" name="pax_count" inputmode="numeric" pattern="[0-9]*" autocomplete="off" value="2">
        </div>
        <div class="bd-ai-field">
          <label for="bdAiBudget">${esc(L.budgetLabel)}</label>
          <input type="text" id="bdAiBudget" name="total_budget" inputmode="numeric" pattern="[0-9]*" autocomplete="off" value="4000000" aria-describedby="bdAiBudgetHint">
          <div class="bd-ai-field-hint" id="bdAiBudgetHint" aria-live="polite"></div>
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
      <input type="text" id="bdAiInput" name="message" maxlength="500" autocomplete="off" enterkeyhint="send" placeholder="${esc(L.placeholder)}" aria-label="${esc(L.placeholder)}">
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
  const elBudgetHint = document.getElementById('bdAiBudgetHint');
  const elStyles = document.getElementById('bdAiStyles');
  const elRunFilter = document.getElementById('bdAiRunFilter');
  const elMessages = document.getElementById('bdAiMessages');
  const elForm = document.getElementById('bdAiForm');
  const elInput = document.getElementById('bdAiInput');

  function computeSuggestedBudget() {
    const p = Math.max(1, Math.min(20, parseInt(elPax ? elPax.value : '2', 10) || 2));
    const d = Math.max(1, Math.min(5, parseInt(elDays ? elDays.value : '2', 10) || 2));
    return Math.min(MAX_AI_BUDGET, Math.max(2000000, Math.round((p * d * 1000000) / 500000) * 500000));
  }

  function clampPax(commitEmpty = false) {
    if (!elPax) return 2;
    const rawStr = String(elPax.value || '').replace(/\D+/g, '');
    if (elPax.value !== rawStr) {
      elPax.value = rawStr;
    }
    if (rawStr === '') {
      if (commitEmpty) elPax.value = '2';
      return 2;
    }
    const parsed = parseInt(rawStr, 10);
    if (!Number.isFinite(parsed)) {
      if (commitEmpty) elPax.value = '2';
      return 2;
    }
    const clamped = Math.max(1, Math.min(20, parsed));
    if (String(clamped) !== rawStr) {
      elPax.value = String(clamped);
    }
    return clamped;
  }

  function commitBudgetOnBlurOrSubmit() {
    if (!elBudget) return;
    const rawStr = String(elBudget.value || '').trim();
    const raw = Number(rawStr);
    if (rawStr === '' || !Number.isFinite(raw) || raw < MIN_AI_BUDGET) {
      elBudget.value = String(userEditedBudget ? MIN_AI_BUDGET : computeSuggestedBudget());
      budgetCappedNotice = false;
    } else if (raw > MAX_AI_BUDGET) {
      elBudget.value = String(MAX_AI_BUDGET);
      budgetCappedNotice = true;
    }
    updateBudgetHint();
    writeStorage();
  }

  function updateBudgetHint() {
    if (!elBudgetHint || !elBudget || !elPax) return;
    const paxVal = Math.max(1, Math.min(20, parseInt(elPax.value, 10) || 2));
    const budVal = Number(elBudget.value);
    const capNote = budgetCappedNotice ? L.budgetMaxNote : '';
    if (!Number.isFinite(budVal) || budVal <= 0) {
      elBudgetHint.textContent = capNote;
      return;
    }
    const perPax = Math.round(budVal / paxVal);
    elBudgetHint.textContent = capNote
      ? `≈ ${fmtVnd(perPax)} ${L.perPersonUnit} ${capNote}`
      : `≈ ${fmtVnd(perPax)} ${L.perPersonUnit}`;
  }
  updateBudgetHint();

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
          budgetExplicit: userEditedBudget,
          subregion: lastSubregion,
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
    if (pf.pax_count && elPax) elPax.value = String(Math.max(1, Math.min(20, parseInt(pf.pax_count, 10) || 2)));
    if (pf.total_budget && elBudget) {
      const clampedBud = Math.max(MIN_AI_BUDGET, Math.min(MAX_AI_BUDGET, Math.round(Number(pf.total_budget) || MIN_AI_BUDGET)));
      elBudget.value = String(clampedBud);
      budgetCappedNotice = Number(pf.total_budget) > MAX_AI_BUDGET;
    }
    if (typeof pf.budget_explicit === 'boolean') userEditedBudget = pf.budget_explicit;
    if (typeof pf.subregion_hint === 'string') lastSubregion = pf.subregion_hint.trim();
    if (pf.style) applyStyleSelection(pf.style);
    updateBudgetHint();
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
        const locId = parseInt(loc.id, 10);
        if (Number.isFinite(locId) && locId > 0) {
          const a = document.createElement('a');
          a.className = 'bd-ai-place-pill';
          a.href = `location_detail.php?id=${locId}`;
          a.target = '_blank';
          a.rel = 'noopener noreferrer';
          a.innerHTML = `<i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span>${esc(loc.name)}</span><i class="bi bi-arrow-up-right bd-ai-pill-ext" aria-hidden="true"></i>`;
          placesWrap.appendChild(a);
        } else {
          const span = document.createElement('span');
          span.className = 'bd-ai-place-pill';
          span.innerHTML = `<i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span>${esc(loc.name)}</span>`;
          placesWrap.appendChild(span);
        }
      });
      div.appendChild(placesWrap);
    }

    const sugProvId = Number(data.suggested_province || 0);
    const ctaSubregion = String(data.suggested_subregion || '').trim();
    const focusSub = String(data.suggested_subregion_name || '').trim()
      || (ctaSubregion ? (SUBREGION_LABELS[ctaSubregion] || '') : '');
    if (sugProvId > 0) {
      const sugProvName = String(data.suggested_province_name || SHORT_PROVINCES[sugProvId] || '').trim();
      const ctaTargetName = focusSub || sugProvName;
      const ctaLabel = ctaTargetName ? L.qaPlanNamed(ctaTargetName) : L.qaPlanBtn;
      const cta = document.createElement('button');
      cta.type = 'button';
      cta.className = 'bd-ai-qa-plan-cta';
      cta.innerHTML = `<i class="bi bi-magic" aria-hidden="true"></i><span>${esc(ctaLabel)}</span>`;
      cta.addEventListener('click', () => {
        if (elProv) {
          const hasOpt = Array.from(elProv.options).some((o) => o.value === String(sugProvId));
          if (hasOpt) elProv.value = String(sugProvId);
        }
        lastSubregion = ctaSubregion;
        writeStorage();
        const ctaPrompt = focusSub
          ? (isEn() ? `Plan a ${focusSub} trip` : `Lập lịch trình ${focusSub}`)
          : '';
        submitRequest(ctaPrompt, true, { subregionHint: ctaSubregion });
      });
      div.appendChild(cta);
    }

    elMessages.appendChild(div);
    scrollBottom();

    if (persist) {
      pushTurn('qa', {
        reply: data.reply || '',
        related_locations: Array.isArray(data.related_locations) ? data.related_locations : [],
        suggested_province: sugProvId,
        suggested_province_name: String(data.suggested_province_name || SHORT_PROVINCES[sugProvId] || ''),
        suggested_subregion: ctaSubregion,
        suggested_subregion_name: focusSub,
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

      const rawPct = Number(plan.budget_percent);
      const pct = Number.isFinite(rawPct) ? Math.min(100, Math.max(0, Math.round(rawPct))) : 0;
      const isWarn = plan.budget_status === 'under_minimum' || plan.budget_status === 'tight';
      const br = plan.breakdown || {};
      const paxCount = Math.max(1, Number(plan.pax_count || 1));
      const perPaxEst = Number(plan.per_person_estimated || Math.round((Number(plan.estimated_total || 0)) / paxCount));
      const roomCount = Number((plan.accommodation && plan.accommodation.room_count) || 0);
      const capLabelText = (!plan.budget_explicit || plan.budget_mode === 'auto') ? L.autoCapLabel : L.capLabel;
      const stayLabelText = roomCount >= 2 ? `${L.stay} (${L.roomsUnit(roomCount)})` : L.stay;
      const perPaxHtml = paxCount >= 2
        ? `<div class="bd-ai-per-pax-line">≈ ${esc(fmtVnd(perPaxEst))} ${esc(L.perPersonUnit)} · ${paxCount} ${esc(L.travelersUnit)}${roomCount >= 2 ? ` · ${esc(L.roomsUnit(roomCount))}` : ''}</div>`
        : '';
      const statusBadgeHtml = data.intent === 'modify'
        ? `<span class="bd-ai-status-badge">${esc(L.updatedTag)}</span>`
        : '';

      const daysHtml = (plan.days_list || []).map((day) => {
        const actsHtml = (day.activities || []).map((a) => {
          const actLocId = parseInt(a.location_id, 10);
          const titlePart = Number.isFinite(actLocId) && actLocId > 0
            ? `<a class="bd-ai-act-link" href="location_detail.php?id=${actLocId}" target="_blank" rel="noopener noreferrer">${esc(a.title)}</a>`
            : `<span>${esc(a.title)}</span>`;
          const costText = a.display_cost_label ? String(a.display_cost_label) : fmtVnd(a.estimated_cost);
          const costCls = a.display_cost_label ? 'bd-ai-act-cost bd-ai-act-cost--ref' : 'bd-ai-act-cost';
          return `
            <div class="bd-ai-act-row">
              <div class="bd-ai-act-main"><span class="bd-ai-act-time">${esc(a.start_time)}</span>${titlePart}</div>
              <span class="${costCls}">${esc(costText)}</span>
            </div>
          `;
        }).join('');
        return `<div><div class="bd-ai-day-title">${esc(day.title)}</div>${actsHtml}</div>`;
      }).join('');

      let logisticsRows = '';
      if (plan.accommodation) {
        const acc = plan.accommodation;
        const accLocId = parseInt(acc.location_id, 10);
        const accNameHtml = Number.isFinite(accLocId) && accLocId > 0
          ? `<a class="bd-ai-act-link" href="location_detail.php?id=${accLocId}" target="_blank" rel="noopener noreferrer">${esc(acc.stay_name)}</a>`
          : `<strong>${esc(acc.stay_name)}</strong>`;
        const accRooms = Math.max(1, Number(acc.room_count || 1));
        const accNights = Math.max(1, Number(acc.nights || plan.nights || 1));
        const accUnit = Number(acc.unit_price_per_night || Math.round((Number(acc.estimated_cost || 0)) / (accRooms * accNights)));
        const accMetaLead = `${L.roomsUnit(accRooms)} × ${L.nightsUnit(accNights)}`;
        const accMetaUnit = accUnit > 0 ? `~${fmtVnd(accUnit)}${L.perRoomNight}` : '';
        const accMetaHtml = accMetaUnit
          ? `${esc(accMetaLead)} · <span class="text-nowrap">${esc(accMetaUnit)}</span>`
          : esc(accMetaLead);
        logisticsRows += `
          <div class="bd-ai-log-row">
            <div class="bd-ai-log-main">
              <i class="bi bi-house-heart-fill text-success" aria-hidden="true"></i>
              <div>
                <div class="bd-ai-log-title">${accNameHtml}</div>
                <div class="bd-ai-log-sub">${accMetaHtml}</div>
              </div>
            </div>
            <span class="bd-ai-log-price">${esc(fmtVnd(acc.estimated_cost || 0))}</span>
          </div>
        `;
      }
      if (plan.transport) {
        const tr = plan.transport;
        const trRoute = tr.departure_point && tr.arrival_point && tr.departure_point !== tr.arrival_point
          ? `${tr.departure_point} ↔ ${tr.arrival_point}`
          : (tr.arrival_point || '');
        const trDur = tr.duration_label ? `<span class="text-nowrap">${esc(tr.duration_label)}</span>` : '';
        const trSubHtml = [trRoute ? esc(trRoute) : '', trDur].filter(Boolean).join(' · ');
        const trCost = Number(tr.estimated_cost || 0);
        logisticsRows += `
          <div class="bd-ai-log-row">
            <div class="bd-ai-log-main">
              <i class="bi bi-bus-front-fill text-warning-emphasis" aria-hidden="true"></i>
              <div>
                <div class="bd-ai-log-title"><strong>${esc(tr.transport_type || L.transport)}</strong></div>
                ${trSubHtml ? `<div class="bd-ai-log-sub">${trSubHtml}</div>` : ''}
              </div>
            </div>
            <span class="bd-ai-log-price">${esc(trCost > 0 ? fmtVnd(trCost) : (isEn() ? 'Self-arranged' : 'Tự túc'))}</span>
          </div>
        `;
      }
      const logisticsHtml = logisticsRows ? `<div class="bd-ai-logistics">${logisticsRows}</div>` : '';

      card.innerHTML = `
        <div class="bd-ai-plan-head">
          <strong>${esc(plan.title)}</strong>
          ${statusBadgeHtml}
        </div>
        <div class="bd-ai-budget-box">
          <div class="bd-ai-budget-row">
            <span>${esc(L.estLabel)}: ${esc(fmtVnd(plan.estimated_total))}</span>
            <span>${esc(capLabelText)}: ${esc(fmtVnd(plan.total_budget))}</span>
          </div>
          ${perPaxHtml}
          <div class="bd-ai-bar"><div class="bd-ai-bar-fill${isWarn ? ' is-warn' : ''}" style="width:${pct}%"></div></div>
          <div class="bd-ai-breakdown">
            <span>${esc(stayLabelText)}: <strong>${esc(fmtVnd(br.stay || 0))}</strong></span>
            <span>${esc(L.food)}: <strong>${esc(fmtVnd(br.food || 0))}</strong></span>
            <span>${esc(L.sights)}: <strong>${esc(fmtVnd(br.attractions || 0))}</strong></span>
            <span>${esc(L.transport)}: <strong>${esc(fmtVnd(br.transport || 0))}</strong></span>
          </div>
          ${plan.budget_note ? `<div class="bd-ai-budget-note">${esc(plan.budget_note)}</div>` : ''}
        </div>
        ${logisticsHtml}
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

      // Remove stale refine chips from older plan cards so only the latest itinerary displays active chips
      elMessages.querySelectorAll('.bd-ai-refine-row').forEach((oldRow) => oldRow.remove());

      // Dynamic context-aware multi-turn quick refinement chips
      const dynamicChips = buildRefineChips(plan);
      if (dynamicChips.length > 0) {
        const refineRow = document.createElement('div');
        refineRow.className = 'bd-ai-refine-row';
        dynamicChips.forEach((rc) => {
          const cb = document.createElement('button');
          cb.type = 'button';
          cb.className = 'bd-ai-refine-chip';
          cb.textContent = rc.label;
          cb.addEventListener('click', () => submitRequest(rc.msg, false));
          refineRow.appendChild(cb);
        });
        div.appendChild(refineRow);
      }
    }

    elMessages.appendChild(div);
    if (plan && window.innerHeight <= 760 && !isPhoneViewport()) {
      setFilterCollapsed(true);
    }
    scrollBottom();

    if (persist) {
      if (plan && typeof plan.subregion_hint === 'string') {
        lastSubregion = plan.subregion_hint.trim();
        writeStorage();
      }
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
      if (typeof f.budgetExplicit === 'boolean') userEditedBudget = f.budgetExplicit;
      if (typeof f.subregion === 'string') lastSubregion = f.subregion.trim();
      if (f.style) applyStyleSelection(f.style);
      budgetCappedNotice = false;
      updateBudgetHint();
    }

    const turns = saved && Array.isArray(saved.turns) ? saved.turns.slice(-MAX_TURNS) : [];
    savedTurns = turns;

    elMessages.setAttribute('aria-live', 'off');
    try {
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
    } finally {
      elMessages.setAttribute('aria-live', 'polite');
    }
  }

  async function handleSavePlan(planToken, btn) {
    if (!isAuthenticated()) {
      renderLoginGate();
      return;
    }
    if (!planToken || btn.disabled) return;
    const foot = btn.closest('.bd-ai-plan-foot');
    if (foot) {
      foot.querySelectorAll('.bd-ai-save-err').forEach((node) => node.remove());
    }
    const showSaveError = (errText) => {
      const msgText = String(errText || L.errGeneric);
      if (foot) {
        const errEl = document.createElement('div');
        errEl.className = 'bd-ai-save-err';
        errEl.setAttribute('role', 'alert');
        const icon = document.createElement('i');
        icon.className = 'bi bi-exclamation-triangle-fill';
        icon.setAttribute('aria-hidden', 'true');
        const span = document.createElement('span');
        span.textContent = msgText;
        errEl.appendChild(icon);
        errEl.appendChild(span);
        foot.appendChild(errEl);
      }
      if (window.showBacDuToast) {
        window.showBacDuToast('danger', esc(msgText));
      }
    };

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
      if (res.ok && data && data.ok && data.redirect_url) {
        window.location.href = data.redirect_url;
        return;
      }
      showSaveError((data && data.message) || L.errGeneric);
    } catch (e) {
      showSaveError(L.errGeneric);
    } finally {
      btn.disabled = false;
      if (origSpan) origSpan.textContent = origText;
    }
  }

  async function resetConversation() {
    if (!isAuthenticated()) return;
    if (isBusy && activeAbortCtrl) {
      resetAborted = true;
      try {
        activeAbortCtrl.abort('reset');
      } catch (e) {
        activeAbortCtrl.abort();
      }
      activeAbortCtrl = null;
      isBusy = false;
      setInteractiveDisabled(false);
    }
    elMessages.querySelectorAll('.bd-ai-typing').forEach((n) => n.remove());
    clearStorage();
    userEditedBudget = false;
    budgetCappedNotice = false;
    lastSubregion = '';
    if (elProv) {
      const defProv = String(cfg.defaultProvinceId || '0');
      const hasDef = Array.from(elProv.options).some((o) => o.value === defProv);
      if (hasDef) {
        elProv.value = defProv;
      } else if (elProv.options.length > 0) {
        elProv.selectedIndex = 0;
      }
    }
    if (elStartDate) elStartDate.value = nextSaturdayIso();
    if (elDays) elDays.value = '2';
    if (elPax) elPax.value = '2';
    if (elBudget) elBudget.value = '4000000';
    applyStyleSelection('balanced');
    updateBudgetHint();
    if (!isPhoneViewport()) {
      setFilterCollapsed(false);
    }
    elMessages.innerHTML = '';
    appendBotText(L.welcome, true, false);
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
  }

  async function submitRequest(customMessage, forcePlan = false, extraOpts = {}) {
    if (!isAuthenticated()) {
      renderLoginGate();
      return;
    }
    if (isBusy) return;
    isBusy = true;
    resetAborted = false;
    setInteractiveDisabled(true);

    const msg = (customMessage !== undefined ? customMessage : elInput.value).trim();
    if (customMessage === undefined) elInput.value = '';

    if (msg === '' && !forcePlan) {
      isBusy = false;
      setInteractiveDisabled(false);
      return;
    }

    clampPax(true);
    commitBudgetOnBlurOrSubmit();

    const useExplicitBudget = userEditedBudget || Boolean(extraOpts && extraOpts.explicitBudget);
    const provText = elProv.options[elProv.selectedIndex] ? elProv.options[elProv.selectedIndex].text : '';
    const displayUser = msg || [
      provText,
      elStartDate ? String(elStartDate.value || '').trim() : '',
      `${elDays ? elDays.value : '2'} ${isEn() ? 'days' : 'ngày'}`,
      `${elPax ? elPax.value : '2'} ${isEn() ? 'travelers' : 'người'}`,
      useExplicitBudget ? fmtVnd(elBudget.value) : L.autoCapLabel,
    ].filter(Boolean).join(' · ');
    appendUserMsg(displayUser, true);

    const typingEl = appendTypingIndicator();
    const ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    activeAbortCtrl = ctrl;
    let abortedReason = '';
    const timeoutId = ctrl ? window.setTimeout(() => {
      abortedReason = 'timeout';
      try {
        ctrl.abort('timeout');
      } catch (err) {
        ctrl.abort();
      }
    }, 34000) : 0;

    try {
      const subHint = (extraOpts && typeof extraOpts.subregionHint === 'string')
        ? extraOpts.subregionHint.trim()
        : (forcePlan ? lastSubregion : '');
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
      fd.append('budget_is_explicit', useExplicitBudget ? '1' : '0');
      fd.append('subregion_hint', subHint);
      fd.append('style', activeStyle);

      const res = await fetch('api/ai_chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd,
        signal: ctrl ? ctrl.signal : undefined,
      });
      if (resetAborted || (ctrl && ctrl.signal.aborted && (ctrl.signal.reason === 'reset' || abortedReason === ''))) {
        typingEl.remove();
        return;
      }
      let data = null;
      try {
        data = await res.json();
      } catch (parseErr) {
        data = null;
      }
      typingEl.remove();

      if (resetAborted) return;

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
      if (resetAborted || (ctrl && ctrl.signal.aborted && ctrl.signal.reason === 'reset')) {
        return;
      }
      if (abortedReason === 'timeout' || (ctrl && ctrl.signal.aborted && ctrl.signal.reason === 'timeout')) {
        appendBotText(L.errTimeout, false, true);
        return;
      }
      appendBotText(L.errGeneric, false, true);
    } finally {
      if (timeoutId) window.clearTimeout(timeoutId);
      if (activeAbortCtrl === ctrl) {
        activeAbortCtrl = null;
      }
      isBusy = false;
      setInteractiveDisabled(false);
    }
  }

  function setFilterCollapsed(collapsed) {
    if (!elFilters || !elToggleFilter) return;
    elFilters.classList.toggle('is-collapsed', collapsed);
    panel.classList.toggle('has-expanded-filters', !collapsed);
    const lbl = collapsed ? L.toggleFilterOpen : L.toggleFilter;
    elToggleFilter.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    elToggleFilter.setAttribute('title', lbl);
    elToggleFilter.setAttribute('aria-label', lbl);
  }

  let bodyLocked = false;
  let lockedScrollY = 0;
  let vpSyncRaf = 0;
  let vpFallbackTimers = [];
  let baselineVpHeight = 0;
  let lastVpWidth = 0;
  let lastSyncedVpHeight = 0;
  let wasKeyboardOpen = false;

  const isPhoneViewport = () => window.innerWidth <= 575.98;
  const isTouchDevice = () => window.matchMedia('(pointer: coarse)').matches;

  function clearVpFallbackTimers() {
    while (vpFallbackTimers.length) {
      clearTimeout(vpFallbackTimers.pop());
    }
  }

  function lockBodyScroll() {
    if (bodyLocked) return;
    lockedScrollY = window.scrollY || window.pageYOffset || document.documentElement.scrollTop || 0;
    bodyLocked = true;
    document.documentElement.classList.add('bd-ai-open');
    document.body.classList.add('bd-ai-open');
    document.body.style.position = 'fixed';
    document.body.style.top = `-${lockedScrollY}px`;
    document.body.style.left = '0';
    document.body.style.right = '0';
    document.body.style.width = '100%';
  }

  function unlockBodyScroll() {
    document.documentElement.classList.remove('bd-ai-open');
    document.body.classList.remove('bd-ai-open');
    if (!bodyLocked) return;
    const restoreY = lockedScrollY;
    bodyLocked = false;
    document.body.style.position = '';
    document.body.style.top = '';
    document.body.style.left = '';
    document.body.style.right = '';
    document.body.style.width = '';
    const prevScrollBehavior = document.documentElement.style.scrollBehavior;
    document.documentElement.style.scrollBehavior = 'auto';
    window.scrollTo(0, restoreY);
    document.documentElement.style.scrollBehavior = prevScrollBehavior;
  }

  function clearPanelMobileStyles() {
    panel.style.height = '';
    panel.style.top = '';
    panel.style.bottom = '';
    panel.classList.remove('is-kb-open');
    wasKeyboardOpen = false;
    lastSyncedVpHeight = 0;
  }

  function syncMobileViewport() {
    vpSyncRaf = 0;
    if (!panel.classList.contains('is-open')) return;

    if (!isPhoneViewport()) {
      unlockBodyScroll();
      clearPanelMobileStyles();
      panel.setAttribute('aria-modal', 'false');
      return;
    }

    lockBodyScroll();
    panel.setAttribute('aria-modal', 'true');

    const vv = window.visualViewport;
    const vpWidth = Math.round(vv ? vv.width : window.innerWidth);
    const vpHeight = Math.round(vv ? Math.min(vv.height, window.innerHeight || vv.height) : window.innerHeight);
    const vpOffsetTop = Math.max(0, Math.round(vv ? vv.offsetTop : 0));

    if (!baselineVpHeight || Math.abs(vpWidth - lastVpWidth) > 40) {
      baselineVpHeight = Math.max(window.innerHeight, vpHeight);
    } else if (vpHeight > baselineVpHeight) {
      baselineVpHeight = vpHeight;
    }
    lastVpWidth = vpWidth;

    const wasNearBottom = (elMessages.scrollHeight - elMessages.scrollTop - elMessages.clientHeight) <= 72;
    const heightShrank = lastSyncedVpHeight > 0 && vpHeight < lastSyncedVpHeight - 20;

    panel.style.top = `${vpOffsetTop}px`;
    panel.style.height = `${vpHeight}px`;
    panel.style.bottom = 'auto';

    const kbOpen = (baselineVpHeight - vpHeight) > 110 || (vpHeight <= 560 && baselineVpHeight >= 660);
    panel.classList.toggle('is-kb-open', kbOpen);

    if (kbOpen && elFilters && !elFilters.contains(document.activeElement) && document.activeElement !== elToggleFilter && !elFilters.classList.contains('is-collapsed')) {
      setFilterCollapsed(true);
    }

    if (kbOpen && (!wasKeyboardOpen || heightShrank || wasNearBottom || document.activeElement === elInput)) {
      if (elFilters && elFilters.contains(document.activeElement) && typeof document.activeElement.scrollIntoView === 'function') {
        document.activeElement.scrollIntoView({ block: 'nearest' });
      } else {
        scrollBottom();
      }
    }

    if (bodyLocked && (window.scrollY || window.pageYOffset) !== 0) {
      window.scrollTo(0, 0);
    }

    wasKeyboardOpen = kbOpen;
    lastSyncedVpHeight = vpHeight;
  }

  function scheduleMobileViewportSync() {
    if (!panel.classList.contains('is-open')) return;
    if (vpSyncRaf) return;
    vpSyncRaf = window.requestAnimationFrame(syncMobileViewport);
  }

  function scheduleDelayedViewportSync(delays) {
    clearVpFallbackTimers();
    scheduleMobileViewportSync();
    delays.forEach((ms) => {
      vpFallbackTimers.push(window.setTimeout(scheduleMobileViewportSync, ms));
    });
  }

  function openPanel(opts = {}) {
    const isPhone = isPhoneViewport();
    const isTouch = isTouchDevice();

    if (isPhone) {
      baselineVpHeight = Math.max(window.innerHeight, window.visualViewport ? Math.round(window.visualViewport.height) : 0);
      lastVpWidth = Math.round(window.visualViewport ? window.visualViewport.width : window.innerWidth);
      lockBodyScroll();
      panel.setAttribute('aria-modal', 'true');
    } else {
      document.body.classList.add('bd-ai-open');
      panel.setAttribute('aria-modal', 'false');
    }

    panel.classList.add('is-open');
    fab.setAttribute('aria-expanded', 'true');
    syncMobileViewport();

    if (!isAuthenticated()) {
      renderLoginGate();
      const loginLink = elMessages.querySelector('.bd-ai-gate-btn--primary');
      if (isPhone) {
        panel.focus({ preventScroll: true });
      } else if (loginLink && !isTouch) {
        loginLink.focus();
      }
      return;
    }

    restoreFromSession(opts);

    // On phones (<= 575px), default the 5-filter drawer collapsed so greeting & messages get full room
    if (isPhone && !opts.expandFilters) {
      setFilterCollapsed(true);
    }

    if (opts.provinceId && elProv) elProv.value = String(opts.provinceId);
    if (opts.startDate && elStartDate) elStartDate.value = String(opts.startDate);
    if (opts.days && elDays) elDays.value = String(opts.days);
    if (opts.pax && elPax) elPax.value = String(opts.pax);
    if (opts.budget && elBudget) {
      elBudget.value = String(opts.budget);
      userEditedBudget = true;
    }
    updateBudgetHint();
    if (opts.provinceId || opts.startDate || opts.days || opts.pax || opts.budget) {
      writeStorage();
    }

    if (elMessages.children.length === 0) {
      appendBotText(L.welcome, true, false);
    }

    if (opts.autoRun) {
      submitRequest(opts.message || '', true);
    } else if (isPhone) {
      panel.focus({ preventScroll: true });
    } else if (!isTouch) {
      elInput.focus();
    }
  }

  function closePanel() {
    const focusWasInside = panel.contains(document.activeElement);
    if (focusWasInside && document.activeElement && typeof document.activeElement.blur === 'function') {
      document.activeElement.blur();
    }
    if (vpSyncRaf) {
      window.cancelAnimationFrame(vpSyncRaf);
      vpSyncRaf = 0;
    }
    clearVpFallbackTimers();
    panel.classList.remove('is-open');
    clearPanelMobileStyles();
    panel.setAttribute('aria-modal', 'false');
    unlockBodyScroll();
    fab.setAttribute('aria-expanded', 'false');
    if (!document.body.classList.contains('modal-open')) {
      fab.focus({ preventScroll: true });
    }
  }

  fab.addEventListener('click', () => {
    if (panel.classList.contains('is-open')) closePanel();
    else openPanel();
  });
  elClose.addEventListener('click', closePanel);
  elReset.addEventListener('click', resetConversation);
  elToggleFilter.addEventListener('click', () => {
    setFilterCollapsed(!elFilters.classList.contains('is-collapsed'));
  });

  [elInput, elProv, elDays, elPax, elBudget, elStartDate].forEach((field) => {
    if (!field) return;
    field.addEventListener('focus', () => {
      if (!isPhoneViewport()) return;
      scheduleDelayedViewportSync([60, 260]);
    });
    field.addEventListener('blur', () => {
      if (!isPhoneViewport()) return;
      scheduleDelayedViewportSync([80, 280]);
    });
  });

  const onViewportResize = () => {
    if (isPhoneViewport()) {
      syncMobileViewport();
      scheduleDelayedViewportSync([50, 180]);
    } else {
      syncMobileViewport();
      scheduleMobileViewportSync();
      if (panel.classList.contains('is-open') && window.innerHeight <= 760 && elMessages.querySelector('.bd-ai-plan-card')) {
        setFilterCollapsed(true);
      }
    }
  };
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', onViewportResize);
    window.visualViewport.addEventListener('scroll', scheduleMobileViewportSync);
  }
  window.addEventListener('resize', onViewportResize);
  window.addEventListener('orientationchange', () => {
    baselineVpHeight = 0;
    scheduleDelayedViewportSync([120, 320]);
  });

  if (elBudget) {
    const onBudgetEdit = () => {
      const digitsOnly = String(elBudget.value || '').replace(/\D+/g, '');
      if (elBudget.value !== digitsOnly) {
        elBudget.value = digitsOnly;
      }
      const raw = Number(digitsOnly);
      if (digitsOnly !== '' && Number.isFinite(raw) && raw > MAX_AI_BUDGET) {
        elBudget.value = String(MAX_AI_BUDGET);
        budgetCappedNotice = true;
      } else {
        budgetCappedNotice = false;
      }
      userEditedBudget = true;
      updateBudgetHint();
      writeStorage();
    };
    elBudget.addEventListener('keydown', (e) => {
      if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && !/[0-9]/.test(e.key)) {
        e.preventDefault();
      }
    });
    elBudget.addEventListener('input', onBudgetEdit);
    elBudget.addEventListener('change', () => {
      onBudgetEdit();
      commitBudgetOnBlurOrSubmit();
    });
    elBudget.addEventListener('blur', commitBudgetOnBlurOrSubmit);
  }

  if (elPax) {
    elPax.addEventListener('keydown', (e) => {
      if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && !/[0-9]/.test(e.key)) {
        e.preventDefault();
      }
    });
    elPax.addEventListener('blur', () => {
      clampPax(true);
      updateBudgetHint();
      writeStorage();
    });
  }

  [elPax, elDays].forEach((ctrl) => {
    if (!ctrl) return;
    const onGroupOrDaysChange = (isCommit) => {
      if (ctrl === elPax) clampPax(Boolean(isCommit));
      if (!userEditedBudget && elBudget && elPax && elDays) {
        elBudget.value = String(computeSuggestedBudget());
        budgetCappedNotice = false;
      }
      updateBudgetHint();
      writeStorage();
    };
    ctrl.addEventListener('input', () => onGroupOrDaysChange(false));
    ctrl.addEventListener('change', () => onGroupOrDaysChange(true));
  });

  if (elProv) {
    elProv.addEventListener('change', () => {
      lastSubregion = '';
      writeStorage();
    });
  }
  if (elStartDate) {
    elStartDate.addEventListener('change', () => writeStorage());
  }

  elStyles.querySelectorAll('.bd-ai-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      applyStyleSelection(chip.dataset.style || 'balanced');
      writeStorage();
    });
  });

  elRunFilter.addEventListener('click', () => submitRequest('', true, { explicitBudget: true }));
  elForm.addEventListener('submit', (e) => {
    e.preventDefault();
    submitRequest(undefined, false);
  });

  document.addEventListener('keydown', (e) => {
    if (!panel.classList.contains('is-open') || document.body.classList.contains('modal-open')) return;
    if (e.key === 'Escape') {
      closePanel();
      return;
    }
    if (e.key === 'Tab' && isPhoneViewport()) {
      const focusables = Array.from(panel.querySelectorAll(
        'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
      )).filter((el) => el.getClientRects().length > 0);
      if (!focusables.length) return;
      const first = focusables[0];
      const last = focusables[focusables.length - 1];
      if (!panel.contains(document.activeElement) || document.activeElement === panel) {
        e.preventDefault();
        (e.shiftKey ? last : first).focus();
      } else if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
      }
    }
  });

  window.BacDuAI = { open: openPanel, close: closePanel, reset: resetConversation };
})();
