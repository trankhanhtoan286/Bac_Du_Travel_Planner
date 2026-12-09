/**
 * BẮC DU (TRAVEL PLANNER) - FRONTEND INTERACTIVE & LEAFLET MAP ENGINE
 */

const BACDU_IS_EN = () => (document.documentElement.lang || '').toLowerCase().startsWith('en');

window.BacDuMap = {
  mapInstance: null,
  markerLayer: null,
  allPoints: [],

  getPinConfig(type) {
    const en = BACDU_IS_EN();
    const map = {
      attraction: { color: '#0f766e', icon: 'bi-compass-fill', label: en ? 'Attraction' : 'Điểm tham quan' },
      food:       { color: '#d97706', icon: 'bi-cup-hot-fill', label: en ? 'Dining' : 'Ăn uống' },
      stay:       { color: '#4f46e5', icon: 'bi-house-heart-fill', label: en ? 'Lodging' : 'Lưu trú' },
      checkin_checkout: { color: '#4f46e5', icon: 'bi-key-fill', label: en ? 'Lodging' : 'Lưu trú' },
      transport:  { color: '#0284c7', icon: 'bi-bus-front-fill', label: en ? 'Transport' : 'Di chuyển' },
      other:      { color: '#64748b', icon: 'bi-geo-alt-fill', label: en ? 'Stop' : 'Điểm dừng' }
    };
    return map[type] || map.attraction;
  },

  createCustomIcon(type) {
    const cfg = this.getPinConfig(type);
    return L.divIcon({
      className: 'custom-leaflet-div-icon',
      html: `<div class="leaflet-pin-marker" style="background:${cfg.color};"><i class="bi ${cfg.icon}"></i></div>`,
      iconSize: [34, 34],
      iconAnchor: [17, 34],
      popupAnchor: [0, -30]
    });
  },

  init(containerId, points, defaultCenter = [21.35, 105.15], defaultZoom = 8) {
    const el = document.getElementById(containerId);
    if (!el || typeof L === 'undefined') return;

    this.containerEl = el;
    this.allPoints = Array.isArray(points) ? points : [];
    if (this.mapInstance) {
      this.mapInstance.remove();
    }

    const isTouch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    const isNarrowMobile = window.innerWidth <= 575.98;
    this.mapInstance = L.map(containerId, {
      scrollWheelZoom: false,
      dragging: !isTouch,
      tap: false,
      preferCanvas: true
    }).setView(defaultCenter, defaultZoom);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors | Bắc Du'
    }).addTo(this.mapInstance);

    if (isTouch || isNarrowMobile) {
      const en = BACDU_IS_EN();
      const lockLbl = en ? 'Tap to drag map' : 'Chạm để kéo bản đồ';
      const unlockLbl = en ? 'Lock map (scroll page)' : 'Khóa bản đồ để cuộn';
      let unlocked = !isTouch;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'bd-map-touch-toggle' + (unlocked ? ' is-unlocked' : '');
      btn.setAttribute('aria-pressed', unlocked ? 'true' : 'false');
      btn.innerHTML = `<i class="bi bi-hand-index-thumb" aria-hidden="true"></i><span>${unlocked ? unlockLbl : lockLbl}</span>`;
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        unlocked = btn.classList.toggle('is-unlocked');
        btn.setAttribute('aria-pressed', unlocked ? 'true' : 'false');
        if (unlocked) {
          this.mapInstance.dragging.enable();
          btn.querySelector('span').textContent = unlockLbl;
        } else {
          this.mapInstance.dragging.disable();
          btn.querySelector('span').textContent = lockLbl;
        }
      });
      if (getComputedStyle(el).position === 'static') el.style.position = 'relative';
      el.appendChild(btn);
    }

    this.markerLayer = L.layerGroup().addTo(this.mapInstance);
    this.renderMarkers('all');

    // Khắc phục lỗi kích thước bản đồ khi nằm trong tab ẩn của Bootstrap
    document.querySelectorAll('[data-bs-toggle="tab"], [data-bs-toggle="pill"]').forEach(tabBtn => {
      tabBtn.addEventListener('shown.bs.tab', () => {
        if (this.mapInstance) {
          setTimeout(() => this.mapInstance.invalidateSize(), 150);
        }
      });
    });
  },

  renderMarkers(dayFilter = 'all', typeFilter = 'all') {
    if (!this.mapInstance || !this.markerLayer) return;
    this.markerLayer.clearLayers();

    const filtered = this.allPoints.filter(pt => {
      const matchDay = (dayFilter === 'all' || String(pt.day_number) === String(dayFilter));
      const matchType = (typeFilter === 'all' || pt.type === typeFilter);
      return matchDay && matchType && pt.lat && pt.lng;
    });

    const bounds = [];
    const polylineCoords = [];

    filtered.forEach((pt, idx) => {
      const lat = parseFloat(pt.lat);
      const lng = parseFloat(pt.lng);
      if (isNaN(lat) || isNaN(lng)) return;

      bounds.push([lat, lng]);
      polylineCoords.push([lat, lng]);

      const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
      const safeUrl = (u, fb) => {
        if (!u) return fb;
        try {
          const parsed = new URL(String(u), window.location.origin);
          return (parsed.protocol === 'http:' || parsed.protocol === 'https:') ? parsed.href : fb;
        } catch (e) {
          return fb;
        }
      };
      const cfg = this.getPinConfig(pt.type);
      const fallbackMapUrl = `https://www.google.com/maps/search/?api=1&query=${lat},${lng}`;
      const gmapView = safeUrl(pt.google_maps_url, fallbackMapUrl);
      const gmapDir = `https://www.google.com/maps/dir/?api=1&destination=${lat},${lng}`;
      const dayNum = Number.isFinite(Number(pt.day_number)) && Number(pt.day_number) > 0 ? Math.trunc(Number(pt.day_number)) : 0;
      const locId = Number.isFinite(Number(pt.location_id)) && Number(pt.location_id) > 0 ? Math.trunc(Number(pt.location_id)) : 0;
      const en = BACDU_IS_EN();
      const dayBadge = dayNum ? `<span class="badge bg-dark me-1">${en ? 'Day' : 'Ngày'} ${dayNum}</span>` : '';
      const timeBadge = pt.time ? `<span class="badge bg-light text-dark border">${esc(pt.time)}</span>` : '';
      const detailBtn = locId
        ? `<a href="location_detail.php?id=${locId}" class="btn btn-sm btn-outline-success py-1 px-2"><i class="bi bi-info-circle" aria-hidden="true"></i> ${en ? 'Details' : 'Chi tiết'}</a>`
        : '';

      const popupHtml = `
        <div style="min-width:175px;max-width:100%;box-sizing:border-box;font-family:'Plus Jakarta Sans',sans-serif;">
          <div class="mb-1">${dayBadge}<span class="badge" style="background:${esc(cfg.color)};">${esc(cfg.label)}</span> ${timeBadge}</div>
          <h6 class="fw-bold mb-1 text-dark">${esc(pt.title || pt.name)}</h6>
          ${pt.subtitle ? `<div class="small text-muted mb-2">${esc(pt.subtitle)}</div>` : ''}
          <div class="d-flex flex-wrap gap-1 mt-2">
            ${detailBtn}
            <a href="${esc(gmapView)}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-light border py-1 px-2">
              <i class="bi bi-geo-alt-fill text-danger" aria-hidden="true"></i> Google Maps
            </a>
            <a href="${gmapDir}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-primary text-white py-1 px-2">
              <i class="bi bi-sign-turn-right-fill" aria-hidden="true"></i> ${en ? 'Directions' : 'Chỉ đường'}
            </a>
          </div>
        </div>
      `;

      const containerW = (this.containerEl && this.containerEl.clientWidth) || window.innerWidth;
      const maxPopW = Math.min(255, Math.max(185, containerW - 48));
      const marker = L.marker([lat, lng], { icon: this.createCustomIcon(pt.type) }).bindPopup(popupHtml, {
        maxWidth: maxPopW,
        autoPanPaddingTopLeft: L.point(14, 56),
        autoPanPaddingBottomRight: L.point(14, 18)
      });
      this.markerLayer.addLayer(marker);
      if (filtered.length === 1 && window.innerWidth >= 576) {
        marker.openPopup();
      }
    });

    if (polylineCoords.length > 1) {
      L.polyline(polylineCoords, {
        color: '#0f5132',
        weight: 3,
        opacity: 0.65,
        dashArray: '6, 8'
      }).addTo(this.markerLayer);
    }

    if (bounds.length === 1) {
      this.mapInstance.setView(bounds[0], 14);
    } else if (bounds.length > 1) {
      this.mapInstance.fitBounds(bounds, { padding: [42, 42], maxZoom: 14 });
    }
  }
};

function copyToClipboard(inputId, btnEl) {
  const input = document.getElementById(inputId);
  if (!input) return;
  input.select();
  input.setSelectionRange(0, 99999);
  navigator.clipboard.writeText(input.value).then(() => {
    if (btnEl) {
      const origHtml = btnEl.innerHTML;
      btnEl.innerHTML = '<i class="bi bi-check2-circle me-1"></i>' + (BACDU_IS_EN() ? 'Copied!' : 'Đã sao chép!');
      btnEl.classList.replace('btn-bacdu', 'btn-success');
      setTimeout(() => {
        btnEl.innerHTML = origHtml;
      }, 2000);
    }
  });
}

document.addEventListener('DOMContentLoaded', () => {
  // Tự động tính ngân sách gợi ý trong Modal "Dùng lịch trình này" khi thay đổi số người
  const paxInput = document.getElementById('clone_pax_count');
  const budgetInput = document.getElementById('clone_planned_budget');
  if (paxInput && budgetInput && paxInput.dataset.refPerPerson) {
    const refPerPerson = parseFloat(paxInput.dataset.refPerPerson) || 0;
    paxInput.addEventListener('input', () => {
      const pax = Math.max(1, Math.min(50, parseInt(paxInput.value || '1', 10)));
      const maxVal = parseFloat(budgetInput.getAttribute('max')) || 200000000;
      budgetInput.value = Math.min(maxVal, Math.round(refPerPerson * pax));
      budgetInput.dispatchEvent(new Event('input', { bubbles: true }));
    });
  }

  // Khống chế nhập số tiền quá lớn trên toàn bộ form tiền tệ (chặn e/E/+/-, cắt cứng theo max & xem trước định dạng VNĐ)
  const moneyFieldSelector = [
    'input[type="number"][name="total_budget"]',
    'input[type="number"][name="planned_budget"]',
    'input[type="number"][name="estimated_amount"]',
    'input[type="number"][name="actual_amount"]',
    'input[type="number"][name="estimated_cost"]',
    'input[type="number"][name="actual_cost"]',
    'input[type="number"][name="ref_price"]',
    'input[type="number"][name="ref_budget_per_person"]',
  ].join(',');

  const fmtMoneyPreview = (val) => {
    const num = Math.max(0, Math.round(Number(val) || 0));
    return BACDU_IS_EN()
      ? num.toLocaleString('en-US') + ' VND'
      : num.toLocaleString('vi-VN') + ' đ';
  };

  const initMoneyInputGuard = (inp) => {
    if (!inp || inp.id === 'bdAiBudget' || inp.dataset.moneyGuardReady === '1') return;
    inp.dataset.moneyGuardReady = '1';

    const isTripBudget = inp.name === 'total_budget' || inp.name === 'planned_budget';
    const maxVal = Math.max(100000, parseInt(inp.getAttribute('max') || (isTripBudget ? '200000000' : '100000000'), 10));
    inp.setAttribute('min', '0');
    inp.setAttribute('max', String(maxVal));
    inp.setAttribute('inputmode', 'numeric');

    let hint = inp.parentElement ? inp.parentElement.querySelector('.bd-money-guard-hint') : null;
    if (!hint && inp.parentElement) {
      hint = document.createElement('div');
      hint.className = 'bd-money-guard-hint font-monospace text-muted mt-1';
      hint.style.fontSize = '0.7rem';
      inp.insertAdjacentElement('afterend', hint);
    }

    const renderHint = (wasCapped) => {
      if (!hint) return;
      const cur = parseInt(String(inp.value || '').replace(/\D+/g, ''), 10) || 0;
      const maxLabel = fmtMoneyPreview(maxVal);
      if (wasCapped) {
        hint.classList.remove('text-muted');
        hint.classList.add('text-danger', 'fw-semibold');
        hint.textContent = BACDU_IS_EN()
          ? `Max allowed: ${maxLabel}`
          : `Chỉ cho phép tối đa ${maxLabel}`;
      } else {
        hint.classList.remove('text-danger', 'fw-semibold');
        hint.classList.add('text-muted');
        hint.textContent = BACDU_IS_EN()
          ? `= ${fmtMoneyPreview(cur)} · Max ${maxLabel}`
          : `= ${fmtMoneyPreview(cur)} · Tối đa ${maxLabel}`;
      }
    };

    const enforceCap = () => {
      const rawStr = String(inp.value || '');
      if (rawStr === '') {
        renderHint(false);
        return;
      }
      const digitsOnly = rawStr.replace(/\D+/g, '');
      if (digitsOnly === '') {
        inp.value = '0';
        renderHint(false);
        return;
      }
      // Chặn ngay chuỗi quá nhiều chữ số trước khi chuyển sang Number
      const maxDigits = String(maxVal).length;
      let wasCapped = false;
      let numericVal = Number(digitsOnly);
      if (digitsOnly.length > maxDigits || !Number.isFinite(numericVal) || numericVal > maxVal) {
        numericVal = maxVal;
        wasCapped = true;
      }
      if (String(numericVal) !== rawStr) {
        inp.value = String(numericVal);
      }
      renderHint(wasCapped);
    };

    inp.addEventListener('keydown', (e) => {
      if (['e', 'E', '+', '-', '.', ','].includes(e.key)) {
        e.preventDefault();
        return;
      }
      // Nếu người dùng gõ thêm chữ số khi đã chạm/vượt trần (và không bôi đen thay thế) -> chặn ngay
      if (/^\d$/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey) {
        const curDigits = String(inp.value || '').replace(/\D+/g, '');
        const hasSelection = typeof inp.selectionStart === 'number' && inp.selectionStart !== inp.selectionEnd;
        if (!hasSelection && curDigits.length >= String(maxVal).length && Number(curDigits) >= maxVal) {
          e.preventDefault();
          renderHint(true);
        }
      }
    });

    inp.addEventListener('input', enforceCap);
    inp.addEventListener('change', enforceCap);
    inp.addEventListener('paste', () => setTimeout(enforceCap, 0));

    // Đồng bộ lại dòng gợi ý mỗi khi mở Modal (trường hợp editExpense / editActivity gán .value bằng JS)
    const parentModal = inp.closest('.modal');
    if (parentModal) {
      parentModal.addEventListener('shown.bs.modal', () => enforceCap());
    }

    renderHint(false);
  };

  document.querySelectorAll(moneyFieldSelector).forEach(initMoneyInputGuard);

  // Tự động ẩn các thông báo Floating Toast sau 4.6 giây (tạm dừng khi rê chuột vào)
  const scheduleToastDismiss = (toastEl) => {
    let timer = setTimeout(() => {
      if (window.bootstrap && bootstrap.Alert) {
        bootstrap.Alert.getOrCreateInstance(toastEl).close();
      } else {
        toastEl.remove();
      }
    }, 4600);
    toastEl.addEventListener('mouseenter', () => clearTimeout(timer));
    toastEl.addEventListener('mouseleave', () => {
      timer = setTimeout(() => {
        if (window.bootstrap && bootstrap.Alert) {
          bootstrap.Alert.getOrCreateInstance(toastEl).close();
        } else {
          toastEl.remove();
        }
      }, 2400);
    });
  };

  document.querySelectorAll('#cinToastStack .cin-flash-banner').forEach(scheduleToastDismiss);

  window.showBacDuToast = function(type, htmlMessage) {
    let stack = document.getElementById('cinToastStack');
    if (!stack) {
      stack = document.createElement('div');
      stack.id = 'cinToastStack';
      stack.className = 'cin-toast-stack';
      stack.setAttribute('aria-live', 'polite');
      document.body.appendChild(stack);
    }
    const iconMap = {
      success: 'bi-check-circle-fill text-success',
      warning: 'bi-exclamation-triangle-fill text-warning',
      danger: 'bi-exclamation-octagon-fill text-danger',
      info: 'bi-info-circle-fill text-info'
    };
    const el = document.createElement('div');
    const safeType = ['success', 'warning', 'danger', 'info'].includes(type) ? type : 'info';
    el.className = `alert alert-dismissible fade show cin-flash-banner cin-flash-${safeType} d-flex align-items-start gap-2`;
    el.setAttribute('role', 'alert');
    el.innerHTML = `
      <i class="bi ${iconMap[type] || iconMap.info} fs-6 mt-1 flex-shrink-0"></i>
      <div class="small lh-sm">${htmlMessage}</div>
      <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert" aria-label="${BACDU_IS_EN() ? 'Close' : 'Đóng'}"></button>
    `;
    stack.appendChild(el);
    scheduleToastDismiss(el);
  };

  // Xử lý thả tim Yêu thích bằng AJAX không tải lại trang (chống nhảy mất vị trí cuộn, hỗ trợ cả trang favorites.php)
  const isFavoritesPage = window.location.pathname.endsWith('/favorites.php') || window.location.pathname === 'favorites.php';
  document.querySelectorAll('form[action="favorites.php"]').forEach(form => {
    const actionInput = form.querySelector('input[name="action"][value="toggle"]');
    if (!actionInput) return;

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button[type="submit"]');
      if (btn && btn.disabled) return;
      if (btn) btn.disabled = true;

      try {
        const fd = new FormData(form);
        fd.append('ajax', '1');
        const res = await fetch('favorites.php', {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          body: fd
        });
        const data = await res.json();

        if (data.require_login && data.login_url) {
          window.location.href = data.login_url;
          return;
        }

        if (data.ok) {
          const navBadge = document.getElementById('navFavBadge');
          if (navBadge) {
            navBadge.textContent = data.fav_count;
            navBadge.classList.toggle('d-none', !(data.fav_count > 0));
          }
          const menuCount = document.getElementById('menuFavCount');
          if (menuCount) {
            menuCount.textContent = data.fav_count;
          }
          if (isFavoritesPage && !data.favorited) {
            const cardCol = form.closest('[class*="col-"]') || form.closest('.field-slip');
            const gridRow = cardCol ? cardCol.parentElement : null;
            if (cardCol) cardCol.remove();
            const visibleFavCount = gridRow ? gridRow.children.length : data.fav_count;
            document.querySelectorAll('.fav-total-count').forEach((countEl) => {
              countEl.textContent = String(visibleFavCount);
            });
            if (gridRow && gridRow.children.length === 0) {
              gridRow.innerHTML = BACDU_IS_EN()
                ? '<div class="col-12"><div class="app-calm-callout"><div>No saved places left in this view. <a href="locations.php" class="fw-bold ms-1">Explore Places Now</a></div></div></div>'
                : '<div class="col-12"><div class="app-calm-callout"><div>Không còn địa điểm nào trong mục này. <a href="locations.php" class="fw-bold ms-1">Khám phá địa điểm ngay</a></div></div></div>';
            }
          } else {
            const icon = form.querySelector('i.bi');
            if (icon) {
              if (data.favorited) {
                icon.className = 'bi bi-heart-fill text-danger';
                if (btn) {
                  btn.title = BACDU_IS_EN() ? 'Remove from Favorites' : 'Bỏ yêu thích';
                  btn.setAttribute('aria-pressed', 'true');
                }
              } else {
                const isLightBtn = btn && btn.classList.contains('btn-light');
                icon.className = isLightBtn ? 'bi bi-heart text-secondary' : 'bi bi-heart';
                if (btn) {
                  btn.title = BACDU_IS_EN() ? 'Save to Favorites' : 'Lưu yêu thích';
                  btn.setAttribute('aria-pressed', 'false');
                }
              }
            }
          }
          if (window.showBacDuToast && data.message) {
            window.showBacDuToast(data.favorited ? 'success' : 'info', data.message);
          }
        }
      } catch (err) {
        form.submit();
      } finally {
        if (btn) btn.disabled = false;
      }
    });
  });

  document.addEventListener('show.bs.modal', (ev) => {
    const modalEl = ev.target;
    if (modalEl && modalEl.parentElement && modalEl.parentElement !== document.body) {
      document.body.appendChild(modalEl);
    }
  });
});

window.toggleAuthPw = function(btn, inputId) {
  const input = document.getElementById(inputId);
  const icon = btn ? btn.querySelector('i') : null;
  if (!input || !icon) return;
  if (input.type === 'password') {
    input.type = 'text';
    icon.className = 'bi bi-eye-slash';
    btn.setAttribute('aria-pressed', 'true');
  } else {
    input.type = 'password';
    icon.className = 'bi bi-eye';
    btn.setAttribute('aria-pressed', 'false');
  }
};
