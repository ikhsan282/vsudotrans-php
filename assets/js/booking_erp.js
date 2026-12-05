/**
 * Controller UI/UX ERP bersama untuk pemesanan Travel & Rental (VSudoTrans).
 * Menangani: Tab Navigation + Hash Sync, Time AM/PM Badge, Tab Kru & Komisi Otomatis,
 * Tab Pembayaran Multi-Baris, Polling & Modal QRIS Otomatis, Preview Kendaraan,
 * serta Validasi Form Lintas Tab.
 */
(function (window, document) {
  'use strict';

  function escHtml(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function parseRp(val) {
    if (typeof window.parseRupiah === 'function') {
      return window.parseRupiah(val);
    }
    if (val === null || val === undefined || val === '') return 0;
    if (typeof val === 'number') return Number.isFinite(val) ? Math.max(0, Math.round(val)) : 0;
    const str = String(val).trim();
    if (!str || str.charAt(0) === '-') return 0;
    if (/^\d+(?:\.\d+)?e[+-]?\d+$/i.test(str)) {
      const expNum = Number(str);
      return Number.isFinite(expNum) ? Math.max(0, Math.round(expNum)) : 0;
    }
    if (/^\d+\.\d{1,2}$/.test(str)) {
      const decNum = parseFloat(str);
      return Number.isFinite(decNum) ? Math.max(0, Math.round(decNum)) : 0;
    }
    const digits = str.replace(/[^0-9]/g, '');
    return digits ? (Math.max(0, Math.round(Number(digits))) || 0) : 0;
  }

  function fmtRp(val) {
    if (typeof window.formatRupiah === 'function') {
      return window.formatRupiah(val);
    }
    const n = parseRp(val);
    if (n === 0) return String(val == null ? '' : val).replace(/[^0-9]/g, '') === '' ? '' : '0';
    if (typeof Intl !== 'undefined' && typeof Intl.NumberFormat === 'function') {
      return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(n);
    }
    return n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  function attachRp(inputEl, hiddenEl, cb) {
    if (!inputEl) return;
    if (typeof window.attachRupiahInput === 'function') {
      window.attachRupiahInput(inputEl, hiddenEl, cb);
      return;
    }
    const maxDigits = window.RUPIAH_MAX_DIGITS || 15;
    inputEl.addEventListener('input', function () {
      let clean = String(this.value || '').replace(/[^0-9]/g, '');
      if (clean.length > maxDigits) clean = clean.slice(0, maxDigits);
      const n = clean === '' ? 0 : (Number(clean) || 0);
      if (hiddenEl) hiddenEl.value = String(n);
      this.value = clean === '' ? '' : (fmtRp(n) || '0');
      if (typeof cb === 'function') cb(n);
    });
  }

  function getFieldVal(el) {
    if (!el) return '';
    if (el.tomselect) return el.tomselect.getValue();
    return el.value || '';
  }

  function initFlatpickrEl(el, onDateChange) {
    if (!el || el.disabled || el._flatpickr || typeof window.flatpickr === 'undefined') return null;
    return window.flatpickr(el, {
      altInput: true,
      altFormat: 'd-M-Y',
      dateFormat: 'Y-m-d',
      altInputClass: 'form-control form-control-sm bg-white',
      allowInput: false,
      onChange: function (selectedDates, dateStr) {
        if (typeof onDateChange === 'function') onDateChange(selectedDates, dateStr);
      }
    });
  }

  function getTabButtonForPane(paneEl) {
    if (!paneEl || !paneEl.id) return null;
    return document.querySelector(`[data-bs-target="#${paneEl.id}"]`);
  }

  function showTabById(tabId) {
    const clean = String(tabId || '').replace(/^#/, '');
    if (!clean) return;
    const btn = document.querySelector(`[data-bs-target="#${clean}"]`);
    if (btn && window.bootstrap && window.bootstrap.Tab) {
      window.bootstrap.Tab.getOrCreateInstance(btn).show();
    }
  }

  function initTabs(opts) {
    const cfg = opts || {};
    const navEl = cfg.tabNavId ? document.getElementById(cfg.tabNavId) : null;
    const activeInput = cfg.activeTabInputId ? document.getElementById(cfg.activeTabInputId) : null;

    if (window.location.hash && /^#tab-(detail|crew|payment|manifest|note|audit)$/.test(window.location.hash)) {
      showTabById(window.location.hash.slice(1));
    } else if (cfg.defaultTab && cfg.defaultTab !== 'detail') {
      showTabById('tab-' + cfg.defaultTab.replace(/^tab-/, ''));
    }

    const buttons = navEl
      ? navEl.querySelectorAll('[data-bs-toggle="tab"]')
      : document.querySelectorAll('.erp-sub-tabs [data-bs-toggle="tab"]');

    buttons.forEach(function (btn) {
      btn.addEventListener('shown.bs.tab', function (ev) {
        const targetSel = ev.target.getAttribute('data-bs-target') || '';
        const shortName = targetSel.replace(/^#tab-/, '') || 'detail';
        if (activeInput) activeInput.value = shortName;
        if (targetSel && window.history && window.history.replaceState) {
          try {
            window.history.replaceState(null, '', targetSel);
          } catch (e) { }
        }
        if (typeof cfg.onTabShown === 'function') {
          cfg.onTabShown(shortName, targetSel);
        }
      });
    });

    return { showTabById: showTabById };
  }

  function bindTimeBadge(timeInputEl, badgeEl) {
    if (!timeInputEl || !badgeEl) return;
    function syncBadge() {
      const val = String(timeInputEl.value || '').trim();
      const m = val.match(/^(\d{1,2}):\d{2}/);
      if (!m) {
        badgeEl.textContent = '--';
        return;
      }
      const hr = parseInt(m[1], 10);
      if (hr < 12) {
        badgeEl.textContent = 'AM (Pagi)';
        badgeEl.className = 'badge bg-info-subtle text-info-emphasis border';
      } else {
        badgeEl.textContent = 'PM (Siang/Malam)';
        badgeEl.className = 'badge bg-primary-subtle text-primary-emphasis border';
      }
    }
    timeInputEl.addEventListener('change', syncBadge);
    timeInputEl.addEventListener('input', syncBadge);
    syncBadge();
  }

  function initVehiclePreview(opts) {
    const cfg = opts || {};
    const vehSel = cfg.vehicleSelectEl;
    const preview = cfg.previewEl;
    if (!vehSel || !preview) return;

    function refresh() {
      const val = String(getFieldVal(vehSel) || '').trim();
      if (!val) {
        preview.style.display = 'none';
        return;
      }
      let plate = '';
      let brand = '';
      let model = '';
      let catName = '';
      let color = '';
      let seat = 0;

      if (vehSel.tomselect && vehSel.tomselect.options && vehSel.tomselect.options[val]) {
        const m = vehSel.tomselect.options[val];
        plate = m.plate || '';
        brand = m.brand || '';
        model = m.model || '';
        catName = m.category_name || '';
        color = m.color || '';
        seat = parseInt(m.seat || 0, 10) || 0;
        if (!plate && m.text) {
          plate = String(m.text).split(' - ')[0] || m.text;
        }
      } else {
        const opt = vehSel.options[vehSel.selectedIndex];
        if (opt) {
          const d = opt.dataset || {};
          plate = d.plate || (opt.textContent || '').split(' - ')[0] || '';
          brand = d.brand || '';
          model = d.model || '';
          catName = d.categoryName || '';
          color = d.color || '';
          seat = parseInt(d.seat || 0, 10) || 0;
        }
      }

      if (cfg.plateEl) cfg.plateEl.textContent = plate || '-';
      if (cfg.modelEl) cfg.modelEl.textContent = [brand, model].filter(Boolean).join(' ') || '-';
      if (cfg.catEl) cfg.catEl.textContent = catName || 'Armada';
      const specParts = [];
      if (color) specParts.push(color);
      if (seat > 0) specParts.push(seat + ' Kursi');
      if (cfg.specsEl) cfg.specsEl.textContent = specParts.join(' • ');
      preview.style.display = '';
    }

    vehSel.addEventListener('change', refresh);
    return { refresh: refresh };
  }

  function initCrewTab(opts) {
    const cfg = opts || {};
    const formId = cfg.formId || 'formTravelBooking';
    const tabCrewPane = document.getElementById('tab-crew');
    const showBbm = cfg.showBbm !== undefined
      ? Boolean(cfg.showBbm)
      : (!tabCrewPane || tabCrewPane.getAttribute('data-show-bbm') !== '0');
    const tbody = document.getElementById('crewTableBody');
    const bbmDisp = document.getElementById('bbmDisplay');
    const bbmVal = document.getElementById('bbmValue');
    const totalOpsEl = document.getElementById('crewTotalOpsDisplay');
    const subtotalEl = document.getElementById('crewSubtotalDisplay');
    const countEl = document.getElementById('crewRecordCount');
    const empTpl = document.getElementById('crewEmployeeOptionsTpl');
    const regSelect = document.getElementById('crewRegulationSelect');
    const btnApplyReg = document.getElementById('btnApplyRegulation');
    const regMsgEl = document.getElementById('crewRegStatusMsg');

    let crewRoles = ['Sopir', 'Sopir 1', 'Sopir 2', 'Sopir Cadangan', 'Kernet', 'Montir', 'Agen'];
    if (Array.isArray(cfg.crewRoles) && cfg.crewRoles.length) {
      crewRoles = cfg.crewRoles.map(String);
    } else if (tabCrewPane && tabCrewPane.getAttribute('data-crew-roles')) {
      try {
        const parsedRoles = JSON.parse(tabCrewPane.getAttribute('data-crew-roles') || '[]');
        if (Array.isArray(parsedRoles) && parsedRoles.length) {
          crewRoles = parsedRoles.map(String);
        }
      } catch (e) { }
    }
    const defaultRole = String(
      cfg.defaultRole
      || (tabCrewPane && tabCrewPane.getAttribute('data-default-role'))
      || crewRoles[0]
      || 'Sopir'
    );

    function recalcCrewTotals() {
      if (!tbody) return;
      const rows = tbody.querySelectorAll('tr.crew-row');
      let crewSum = 0;
      rows.forEach(function (tr, idx) {
        const numCell = tr.querySelector('.crew-row-num');
        if (numCell) numCell.textContent = String(idx + 1);
        const hv = tr.querySelector('.crew-amt-value');
        crewSum += hv ? parseRp(hv.value) : 0;
      });
      const bbmAmt = (showBbm && bbmVal) ? parseRp(bbmVal.value) : 0;
      if (subtotalEl) {
        const subFmt = fmtRp(crewSum) || '0';
        if (subtotalEl.tagName === 'INPUT') subtotalEl.value = subFmt;
        else subtotalEl.textContent = 'Rp ' + subFmt;
      }
      if (totalOpsEl) totalOpsEl.value = fmtRp(bbmAmt + crewSum) || '0';
      if (countEl) countEl.textContent = rows.length + ' baris';
    }

    function syncEmpMeta(tr) {
      const empSel = tr.querySelector('.crew-emp-select');
      const orgInp = tr.querySelector('.crew-org-input');
      const posInp = tr.querySelector('.crew-pos-input');
      if (!empSel) return;
      const val = String(getFieldVal(empSel) || '').trim();
      let org = '';
      let pos = '';
      if (val) {
        if (empSel.tomselect && empSel.tomselect.options && empSel.tomselect.options[val]) {
          const meta = empSel.tomselect.options[val];
          org = meta.job_title || '';
          pos = meta.job_position || '';
        }
        if (!org && !pos && empSel.selectedIndex >= 0) {
          const opt = empSel.options[empSel.selectedIndex];
          if (opt) {
            org = opt.getAttribute('data-org') || '';
            pos = opt.getAttribute('data-pos') || '';
          }
        }
      }
      if (orgInp) orgInp.value = org;
      if (posInp) posInp.value = pos;
    }

    function bindCrewRow(tr) {
      if (!tr || tr.dataset.crewBound === '1') return;
      tr.dataset.crewBound = '1';

      const amtDisp = tr.querySelector('.crew-amt-display');
      const amtVal = tr.querySelector('.crew-amt-value');
      if (amtDisp && !amtDisp.readOnly) {
        attachRp(amtDisp, amtVal, recalcCrewTotals);
      }

      const empSel = tr.querySelector('.crew-emp-select');
      if (empSel) {
        if (typeof window.initTsSelect === 'function' && !empSel.tomselect && !empSel.disabled) {
          window.initTsSelect(empSel);
        }
        empSel.addEventListener('change', function () {
          syncEmpMeta(tr);
        });
        syncEmpMeta(tr);
      }

      const btnRem = tr.querySelector('.btn-remove-crew');
      if (btnRem) {
        btnRem.addEventListener('click', function () {
          if (!tbody) return;
          if (empSel && empSel.tomselect) {
            try { empSel.tomselect.destroy(); } catch (e) { }
          }
          tr.remove();
          recalcCrewTotals();
        });
      }
    }

    function addCrewRow(defaultType, defaultEmpId, defaultAmt) {
      if (!tbody || !cfg.canManage) return null;
      const roleVal = defaultType || defaultRole;
      const amtNum = parseRp(defaultAmt || 0);
      const roleOptionsHtml = (crewRoles.includes(roleVal) ? crewRoles : crewRoles.concat([roleVal]))
        .map(function (r) {
          return '<option value="' + escHtml(r) + '"' + (r === roleVal ? ' selected' : '') + '>' + escHtml(r) + '</option>';
        }).join('');
      const empOptionsHtml = empTpl ? empTpl.innerHTML : '<option value="">-- Pilih Karyawan --</option>';

      const tr = document.createElement('tr');
      tr.className = 'crew-row';
      tr.innerHTML = '' +
        '<td class="text-center text-muted crew-row-num">1</td>' +
        '<td><select class="form-select form-select-sm crew-type-select" name="crew_type[]" form="' + escHtml(formId) + '">' + roleOptionsHtml + '</select></td>' +
        '<td><select class="form-select form-select-sm ts-select crew-emp-select" name="crew_employee_id[]" form="' + escHtml(formId) + '"' +
        ' data-ts-url="' + escHtml(cfg.appUrl) + '/pages/employees/options.php"' +
        ' data-ts-company="' + Number(cfg.companyId || 0) + '"' +
        ' data-ts-limit="30" data-ts-dropdown-parent="body" data-ts-placeholder="-- Pilih Karyawan --">' + empOptionsHtml + '</select></td>' +
        '<td><input type="text" class="form-control form-control-sm bg-light crew-org-input" value="" readonly></td>' +
        '<td><input type="text" class="form-control form-control-sm bg-light crew-pos-input" value="" readonly></td>' +
        '<td>' +
        '<input type="text" inputmode="numeric" class="form-control form-control-sm text-end fw-semibold crew-amt-display" value="' + escHtml(fmtRp(amtNum) || '0') + '" placeholder="0">' +
        '<input type="hidden" name="crew_amount[]" class="crew-amt-value" form="' + escHtml(formId) + '" value="' + amtNum + '">' +
        '</td>' +
        '<td class="text-center"><button type="button" class="btn btn-sm btn-link text-danger p-0 btn-remove-crew" title="Hapus baris"><i class="bi bi-x-lg"></i></button></td>';

      tbody.appendChild(tr);
      const empSel = tr.querySelector('.crew-emp-select');
      if (defaultEmpId && empSel) {
        empSel.value = String(defaultEmpId);
      }
      bindCrewRow(tr);
      recalcCrewTotals();
      return tr;
    }

    function setRegMsg(cls, text) {
      if (!regMsgEl) return;
      regMsgEl.className = 'small fw-normal ms-1 ' + (cls || 'text-muted');
      regMsgEl.textContent = text || '';
    }

    async function applyRegulationAuto() {
      const regId = regSelect ? (parseInt(regSelect.value || '0', 10) || 0) : 0;
      const catId = typeof cfg.getCategoryId === 'function' ? (parseInt(cfg.getCategoryId() || '0', 10) || 0) : 0;
      const totalPrice = typeof cfg.getTotalPrice === 'function' ? parseRp(cfg.getTotalPrice()) : 0;
      const startDate = typeof cfg.getStartDate === 'function' ? (cfg.getStartDate() || '') : '';
      const trip = typeof cfg.getTrip === 'function' ? (parseFloat(cfg.getTrip() || '1') || 1) : 1;
      const paxCount = typeof cfg.getPaxCount === 'function' ? Math.max(1, parseInt(cfg.getPaxCount() || '1', 10) || 1) : 1;

      if (!regId && !catId) {
        setRegMsg('text-warning fw-semibold', 'Pilih Kategori Layanan di tab Detail terlebih dahulu.');
        return;
      }

      if (btnApplyReg) {
        btnApplyReg.disabled = true;
        if (window.vstLoader && window.vstLoader.setButtonLoading) {
          window.vstLoader.setButtonLoading(btnApplyReg, 'Menghitung…');
        }
      }
      if (window.vstLoader && window.vstLoader.setFieldLoading) {
        if (showBbm && bbmDisp) window.vstLoader.setFieldLoading(bbmDisp, true);
        if (tbody) tbody.querySelectorAll('.crew-amt-display').forEach(function (inp) {
          window.vstLoader.setFieldLoading(inp, true);
        });
      }
      setRegMsg('text-muted', showBbm ? 'Menghitung komisi dan BBM...' : 'Menghitung komisi...');

      try {
        const qs = new URLSearchParams({
          company_id: String(cfg.companyId || 0),
          regulation_id: String(regId),
          category_vehicle_id: String(catId),
          trip: String(trip),
          start_date: String(startDate),
          total_price: String(totalPrice),
          pax_count: String(paxCount)
        });
        const res = await fetch(cfg.appUrl + '/pages/transport/regulations/match_api.php?' + qs.toString(), {
          headers: { Accept: 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data || !data.ok) {
          setRegMsg('text-danger fw-semibold', (data && data.error) || 'Peraturan komisi yang sesuai tidak ditemukan.');
          return;
        }

        const calc = data.calculated || {};
        if (showBbm) {
          const bbmNew = parseRp(calc.bbm || 0);
          if (bbmVal) bbmVal.value = String(bbmNew);
          if (bbmDisp) bbmDisp.value = fmtRp(bbmNew) || '0';
        }

        // Pisahkan baris yang sudah dibayar (terkunci) dengan baris yang boleh diperbarui
        const allDomRows = tbody ? Array.from(tbody.querySelectorAll('tr.crew-row')) : [];
        const editableDomRows = allDomRows.filter(function (tr) {
          return !(parseInt(tr.getAttribute('data-paid-tx') || '0', 10) > 0);
        });
        const existingByRole = {};
        editableDomRows.forEach(function (tr) {
          const rSel = tr.querySelector('.crew-type-select');
          const eSel = tr.querySelector('.crew-emp-select');
          const role = rSel ? String(rSel.value || '') : '';
          const empId = eSel ? String(getFieldVal(eSel) || '') : '';
          if (role && empId) {
            if (!existingByRole[role]) existingByRole[role] = [];
            existingByRole[role].push(empId);
          }
        });

        const regRows = Array.isArray(calc.crew_rows) ? calc.crew_rows : [];
        if (regRows.length > 0 && tbody) {
          regRows.forEach(function (rr, i) {
            const roleName = rr.type || 'Sopir';
            const amtVal = parseRp(rr.amount || 0);
            const matchedEmp = existingByRole[roleName] && existingByRole[roleName].length
              ? existingByRole[roleName].shift()
              : '';
            if (i < editableDomRows.length) {
              const rowEl = editableDomRows[i];
              const tSel = rowEl.querySelector('.crew-type-select');
              const eSel = rowEl.querySelector('.crew-emp-select');
              const aDisp = rowEl.querySelector('.crew-amt-display');
              const aHid = rowEl.querySelector('.crew-amt-value');
              if (tSel) {
                if (!Array.from(tSel.options).some(o => o.value === roleName)) {
                  const opt = document.createElement('option');
                  opt.value = roleName;
                  opt.textContent = roleName;
                  tSel.appendChild(opt);
                }
                tSel.value = roleName;
              }
              if (aDisp) aDisp.value = fmtRp(amtVal) || '0';
              if (aHid) aHid.value = String(amtVal);
              if (eSel) {
                if (eSel.tomselect) eSel.tomselect.setValue(matchedEmp || '', true);
                else eSel.value = matchedEmp || '';
                syncEmpMeta(rowEl);
              }
            } else {
              addCrewRow(roleName, matchedEmp, amtVal);
            }
          });
          for (let j = regRows.length; j < editableDomRows.length; j++) {
            const extraRow = editableDomRows[j];
            const extraEmpSel = extraRow.querySelector('.crew-emp-select');
            if (extraEmpSel && extraEmpSel.tomselect) {
              try { extraEmpSel.tomselect.destroy(); } catch (e) { }
            }
            extraRow.remove();
          }
        }

        recalcCrewTotals();
        const regInfo = data.regulation || {};
        if (regSelect && regInfo.id && !regSelect.value) {
          regSelect.value = String(regInfo.id);
        }
        const hasPerPax = regRows.some(function (r) { return String(r.calc_type || '').toLowerCase() === 'per penumpang'; });
        const qtyLabel = typeof cfg.getQtyUnitLabel === 'function' ? String(cfg.getQtyUnitLabel() || 'penumpang') : 'penumpang';
        const paxSuffix = (hasPerPax && paxCount > 1) ? (' (' + paxCount + ' ' + qtyLabel + ')') : '';
        setRegMsg('text-success fw-semibold', 'Komisi berhasil dihitung: ' + (regInfo.note || regInfo.category_name || 'OK') + paxSuffix);
      } catch (err) {
        setRegMsg('text-danger fw-semibold', 'Gagal menghubungi layanan peraturan komisi.');
      } finally {
        if (btnApplyReg) {
          if (window.vstLoader && window.vstLoader.clearButtonLoading) {
            window.vstLoader.clearButtonLoading(btnApplyReg);
          }
          btnApplyReg.disabled = false;
        }
        if (window.vstLoader && window.vstLoader.setFieldLoading) {
          if (showBbm && bbmDisp) window.vstLoader.setFieldLoading(bbmDisp, false);
          if (tbody) tbody.querySelectorAll('.crew-amt-display').forEach(function (inp) {
            window.vstLoader.setFieldLoading(inp, false);
          });
        }
      }
    }

    if (showBbm && bbmDisp && !bbmDisp.readOnly) {
      attachRp(bbmDisp, bbmVal, recalcCrewTotals);
    }
    if (showBbm && bbmVal) {
      bbmVal.addEventListener('change', function () {
        if (bbmDisp) bbmDisp.value = fmtRp(this.value) || '0';
        recalcCrewTotals();
      });
    }
    if (tbody) {
      tbody.querySelectorAll('tr.crew-row').forEach(bindCrewRow);
    }
    recalcCrewTotals();

    const btnAdd = document.getElementById('btnAddCrewRow');
    const btnFootAdd = document.getElementById('btnCrewFooterAdd');
    const btnFootRem = document.getElementById('btnCrewFooterRemove');
    if (btnAdd) btnAdd.addEventListener('click', function () { addCrewRow(defaultRole, '', 0); });
    if (btnFootAdd) btnFootAdd.addEventListener('click', function () { addCrewRow(defaultRole, '', 0); });
    if (btnFootRem) {
      btnFootRem.addEventListener('click', function () {
        if (!tbody) return;
        const rows = tbody.querySelectorAll('tr.crew-row');
        if (rows.length > 0) {
          const rmBtn = rows[rows.length - 1].querySelector('.btn-remove-crew');
          if (rmBtn) rmBtn.click();
        }
      });
    }
    if (btnApplyReg) {
      btnApplyReg.addEventListener('click', applyRegulationAuto);
    }

    return {
      recalcCrewTotals: recalcCrewTotals,
      addCrewRow: addCrewRow
    };
  }

  function initPaymentTab(opts) {
    const cfg = opts || {};
    const formId = cfg.formId || 'formTravelBooking';
    const isDetailMode = Boolean(cfg.isDetailMode);
    const tbody = document.getElementById('payTableBody');
    const totalDisp = document.getElementById('payTotalDisplay');
    const subtotalEl = document.getElementById('paySubtotalDisplay');
    const countEl = document.getElementById('payRecordCount');
    const overAlert = document.getElementById('payOverpayAlert');
    const overMsg = document.getElementById('payOverpayMsg');
    const remDispEl = cfg.remainingDisplayEl || document.getElementById('qrisRemainingDisplay');
    const overBadgeEl = document.getElementById('qrisOverpayBadge');
    const todayIso = cfg.todayIso || new Date().toISOString().slice(0, 10);
    const taxPct = Number(cfg.taxPercent || 0);
    const origBookingPrice = Number(cfg.origBookingPrice || 0);
    let origInvoiceTotal = Number(cfg.invoiceTotal || 0);

    const payTypeOpts = ['Down Payment (DP)', 'Pelunasan', 'Pembayaran Penuh (Full)'];
    const payMethodOpts = ['Transfer', 'Tunai', 'QRIS', 'EDC / Kartu'];

    function getExpectedBillTotal() {
      const liveBill = typeof cfg.getBillTotal === 'function' ? parseRp(cfg.getBillTotal()) : 0;
      if (isDetailMode && origInvoiceTotal > 0 && taxPct !== 0 && Math.round(liveBill) === Math.round(origBookingPrice)) {
        return Math.round(origInvoiceTotal);
      }
      return Math.round(liveBill * (1 + (taxPct / 100)));
    }

    function setInvoiceTotal(v) {
      if (typeof v === 'number' && Number.isFinite(v)) {
        origInvoiceTotal = v;
      }
    }

    function getPaySum() {
      if (!tbody) return 0;
      let sum = 0;
      tbody.querySelectorAll('tr.pay-row .pay-amt-value').forEach(function (inp) {
        sum += parseRp(inp.value);
      });
      return sum;
    }

    function getValidationState(sumOpt) {
      const paySum = sumOpt !== undefined ? sumOpt : getPaySum();
      const billTotal = getExpectedBillTotal();
      const exceeded = billTotal > 0 ? (paySum > billTotal + 0.001) : (paySum > 0);
      return { paySum: paySum, billTotal: billTotal, exceeded: exceeded };
    }

    function recalcPayTotals() {
      if (!tbody) return 0;
      const rows = tbody.querySelectorAll('tr.pay-row');
      let sum = 0;
      rows.forEach(function (tr, idx) {
        const num = tr.querySelector('.pay-row-num');
        if (num) num.textContent = String(idx + 1);
        const hv = tr.querySelector('.pay-amt-value');
        sum += hv ? parseRp(hv.value) : 0;
      });
      const sumFmt = fmtRp(sum) || '0';
      if (totalDisp) totalDisp.value = sumFmt;
      if (subtotalEl) {
        if (subtotalEl.tagName === 'INPUT') subtotalEl.value = sumFmt;
        else subtotalEl.textContent = 'Rp ' + sumFmt;
      }
      if (countEl) countEl.textContent = rows.length + ' pembayaran';

      const st = getValidationState(sum);
      const billTotal = st.billTotal;
      const exceeded = st.exceeded;
      const sisa = Math.round(billTotal - sum);

      if (remDispEl) {
        if (exceeded) {
          remDispEl.textContent = 'Rp 0';
          remDispEl.className = 'text-danger fw-bold';
        } else {
          remDispEl.textContent = sisa > 0 ? ('Rp ' + (fmtRp(sisa) || '0')) : 'Lunas (Rp 0)';
          remDispEl.className = sisa > 0 ? 'text-danger fw-bold' : 'text-success fw-bold';
        }
      }
      if (overBadgeEl) {
        if (exceeded) {
          overBadgeEl.textContent = 'Lebih Bayar +Rp ' + (fmtRp(Math.abs(sisa)) || '0');
          overBadgeEl.classList.remove('d-none');
        } else {
          overBadgeEl.textContent = '';
          overBadgeEl.classList.add('d-none');
        }
      }

      if (overAlert && overMsg) {
        if (exceeded) {
          overMsg.textContent = 'Total pembayaran (Rp ' + sumFmt + ') tidak boleh melebihi ' +
            (isDetailMode ? 'total tagihan' : 'total harga') + ' (Rp ' + (fmtRp(billTotal) || '0') + ').';
          overAlert.classList.remove('d-none');
        } else {
          overAlert.classList.add('d-none');
          overMsg.textContent = '';
        }
      }
      [totalDisp, subtotalEl].forEach(function (el) {
        if (!el) return;
        el.classList.toggle('is-invalid', exceeded);
        el.classList.toggle('text-danger', exceeded);
      });
      rows.forEach(function (tr) {
        const disp = tr.querySelector('.pay-amt-display');
        const hid = tr.querySelector('.pay-amt-value');
        if (!disp || disp.readOnly) return;
        const rowOver = exceeded && parseRp(hid ? hid.value : '0') > 0;
        disp.classList.toggle('is-invalid', rowOver);
        disp.classList.toggle('text-danger', rowOver);
      });
      syncPayActionButtons({
        billTotal: billTotal,
        paySum: sum
      });
      if (typeof cfg.onChange === 'function') cfg.onChange(sum, billTotal);
      return sum;
    }

    function bindPayRow(tr) {
      if (!tr || tr.dataset.payBound === '1') return;
      tr.dataset.payBound = '1';

      const fileInp = tr.querySelector('.pay-file-input');
      const fileLbl = tr.querySelector('.pay-file-label');
      if (fileInp && fileLbl) {
        fileInp.addEventListener('change', function () {
          if (this.files && this.files.length > 0) {
            fileLbl.textContent = this.files[0].name;
            fileLbl.classList.remove('text-muted', 'btn', 'btn-sm', 'btn-outline-primary', 'py-0', 'px-2');
            fileLbl.classList.add('text-success', 'fw-semibold', 'small');
          }
        });
      }

      const dateInp = tr.querySelector('.flatpickr-date');
      if (dateInp && !dateInp.disabled) {
        initFlatpickrEl(dateInp);
      }

      const amtDisp = tr.querySelector('.pay-amt-display');
      const amtVal = tr.querySelector('.pay-amt-value');
      if (amtDisp && !amtDisp.readOnly) {
        attachRp(amtDisp, amtVal, recalcPayTotals);
      }

      const btnRem = tr.querySelector('.btn-remove-pay');
      if (btnRem) {
        btnRem.addEventListener('click', function () {
          if (!tbody) return;
          tr.remove();
          recalcPayTotals();
        });
      }
    }

    function addPayRow(defaultType, defaultMethod, defaultDate, defaultAmt) {
      if (!tbody || !cfg.canManage) return null;
      const pt = defaultType || 'Down Payment (DP)';
      const pm = defaultMethod || 'Transfer';
      const pd = defaultDate || todayIso;
      const amtNum = parseRp(defaultAmt || 0);

      const ptHtml = payTypeOpts.map(function (o) {
        return '<option value="' + escHtml(o) + '"' + (o === pt ? ' selected' : '') + '>' + escHtml(o) + '</option>';
      }).join('');
      const pmHtml = payMethodOpts.map(function (o) {
        return '<option value="' + escHtml(o) + '"' + (o === pm ? ' selected' : '') + '>' + escHtml(o) + '</option>';
      }).join('');

      const tr = document.createElement('tr');
      tr.className = 'pay-row';
      tr.setAttribute('data-payment-id', '0');
      tr.innerHTML = '' +
        '<td class="text-center text-muted pay-row-num">1</td>' +
        '<td>' +
        '<input type="hidden" name="pay_id[]" form="' + escHtml(formId) + '" value="0">' +
        '<div class="d-flex align-items-center gap-2">' +
        '<span class="text-muted small pay-file-label">Belum ada bukti</span>' +
        '<label class="btn btn-sm btn-outline-secondary py-0 px-2 ms-auto mb-0" title="Pilih bukti pembayaran">' +
        '<i class="bi bi-paperclip"></i>' +
        '<input type="file" name="pay_proof[]" form="' + escHtml(formId) + '" class="d-none pay-file-input" accept="image/*,application/pdf">' +
        '</label>' +
        '</div>' +
        '</td>' +
        '<td><select class="form-select form-select-sm pay-type-select" name="pay_type[]" form="' + escHtml(formId) + '">' + ptHtml + '</select></td>' +
        '<td><select class="form-select form-select-sm pay-method-select" name="pay_method[]" form="' + escHtml(formId) + '">' + pmHtml + '</select></td>' +
        '<td><input type="text" class="form-control form-control-sm bg-white flatpickr-date pay-date-input" name="pay_date[]" form="' + escHtml(formId) + '" value="' + escHtml(pd) + '" placeholder="dd-MMM-yyyy"></td>' +
        '<td>' +
        '<input type="text" inputmode="numeric" class="form-control form-control-sm text-end fw-semibold pay-amt-display" value="' + escHtml(fmtRp(amtNum) || '0') + '" placeholder="0">' +
        '<input type="hidden" name="pay_amount[]" class="pay-amt-value" form="' + escHtml(formId) + '" value="' + amtNum + '">' +
        '</td>' +
        '<td class="text-center"><button type="button" class="btn btn-sm btn-link text-danger p-0 btn-remove-pay" title="Hapus baris"><i class="bi bi-x-lg"></i></button></td>';

      tbody.appendChild(tr);
      bindPayRow(tr);
      recalcPayTotals();
      return tr;
    }

    function appendAutoQrisRow(p) {
      if (!tbody || !p || !p.id) return false;
      if (tbody.querySelector('tr.pay-row[data-payment-id="' + Number(p.id) + '"]')) {
        return false;
      }
      const ptOpts = payTypeOpts.slice();
      if (p.pay_type && !ptOpts.includes(p.pay_type)) ptOpts.push(p.pay_type);
      const pmOpts = payMethodOpts.slice();
      if (p.pay_method && !pmOpts.includes(p.pay_method)) pmOpts.push(p.pay_method);

      const ptHtml = ptOpts.map(function (o) {
        return '<option value="' + escHtml(o) + '"' + (o === (p.pay_type || 'Pelunasan') ? ' selected' : '') + '>' + escHtml(o) + '</option>';
      }).join('');
      const pmHtml = pmOpts.map(function (o) {
        return '<option value="' + escHtml(o) + '"' + (o === (p.pay_method || 'QRIS') ? ' selected' : '') + '>' + escHtml(o) + '</option>';
      }).join('');

      const proofHtml = p.proof_url
        ? '<a href="' + escHtml(p.proof_url) + '" target="_blank" class="small text-decoration-none"><i class="bi bi-paperclip me-1"></i>Bukti</a>'
        : '';

      const tr = document.createElement('tr');
      tr.className = 'pay-row table-success';
      tr.setAttribute('data-payment-id', String(Number(p.id)));
      tr.innerHTML = '' +
        '<td class="text-center text-muted pay-row-num">1</td>' +
        '<td>' +
        '<input type="hidden" name="pay_id[]" form="' + escHtml(formId) + '" value="' + Number(p.id) + '">' +
        '<div class="d-flex flex-wrap align-items-center gap-2">' +
        '<span class="badge bg-success-subtle text-success border"><i class="bi bi-qr-code me-1"></i>Verified QRIS</span>' +
        proofHtml +
        (cfg.canManage ? '<input type="file" name="pay_proof[]" form="' + escHtml(formId) + '" class="d-none" tabindex="-1">' : '') +
        '</div>' +
        '</td>' +
        '<td><select class="form-select form-select-sm pay-type-select" disabled>' + ptHtml + '</select><input type="hidden" name="pay_type[]" form="' + escHtml(formId) + '" value="' + escHtml(p.pay_type || 'Pelunasan') + '"></td>' +
        '<td><select class="form-select form-select-sm pay-method-select" disabled>' + pmHtml + '</select><input type="hidden" name="pay_method[]" form="' + escHtml(formId) + '" value="' + escHtml(p.pay_method || 'QRIS') + '"></td>' +
        '<td><input type="text" class="form-control form-control-sm bg-light" value="' + escHtml(p.pay_date_fmt || p.pay_date || todayIso) + '" disabled><input type="hidden" name="pay_date[]" form="' + escHtml(formId) + '" value="' + escHtml(p.pay_date || todayIso) + '"></td>' +
        '<td>' +
        '<input type="text" inputmode="numeric" class="form-control form-control-sm text-end fw-semibold pay-amt-display" value="' + escHtml(p.amount_fmt || fmtRp(p.amount || 0)) + '" readonly>' +
        '<input type="hidden" name="pay_amount[]" class="pay-amt-value" form="' + escHtml(formId) + '" value="' + Number(p.amount || 0) + '">' +
        '</td>' +
        (cfg.canManage ? '<td class="text-center"><i class="bi bi-lock-fill text-muted small" title="Pembayaran terverifikasi otomatis oleh QRIS"></i></td>' : '');

      tbody.appendChild(tr);
      recalcPayTotals();
      setTimeout(function () { tr.classList.remove('table-success'); }, 4000);
      return true;
    }

    if (tbody) {
      tbody.querySelectorAll('tr.pay-row').forEach(bindPayRow);
    }
    recalcPayTotals();

    const btnAdd = document.getElementById('btnAddPayRow');
    const btnFootAdd = document.getElementById('btnPayFooterAdd');
    const btnFootRem = document.getElementById('btnPayFooterRemove');
    if (btnAdd) btnAdd.addEventListener('click', function () { addPayRow('Down Payment (DP)', 'Transfer', todayIso, 0); });
    if (btnFootAdd) btnFootAdd.addEventListener('click', function () { addPayRow('Down Payment (DP)', 'Transfer', todayIso, 0); });
    if (btnFootRem) {
      btnFootRem.addEventListener('click', function () {
        if (!tbody) return;
        const rows = tbody.querySelectorAll('tr.pay-row');
        for (let i = rows.length - 1; i >= 0; i--) {
          const rmBtn = rows[i].querySelector('.btn-remove-pay');
          if (rmBtn) {
            rmBtn.click();
            break;
          }
        }
      });
    }

    bindQuickPayButtons({
      tbody: tbody,
      getBillTotal: getExpectedBillTotal,
      recalc: recalcPayTotals,
      addRow: function () { return addPayRow('Down Payment (DP)', 'Transfer', todayIso, 0); },
      isDetailMode: isDetailMode
    });

    return {
      recalcPayTotals: recalcPayTotals,
      addPayRow: addPayRow,
      appendAutoQrisRow: appendAutoQrisRow,
      getPaySum: getPaySum,
      getExpectedBillTotal: getExpectedBillTotal,
      getValidationState: getValidationState,
      setInvoiceTotal: setInvoiceTotal
    };
  }

  let lastPayActionState = { billTotal: 0, paySum: 0 };
  function syncPayActionButtons(opts) {
    const cfg = opts || lastPayActionState;
    const billTotal = Math.max(0, Math.round(parseFloat(cfg.billTotal) || 0));
    const paySum = Math.max(0, Math.round(parseFloat(cfg.paySum) || 0));
    lastPayActionState = { billTotal: billTotal, paySum: paySum };

    const statusSel = document.getElementById('bookingStatusSelect') || document.querySelector('select[name="booking_status"]');
    if (statusSel && statusSel.dataset.payActBound !== '1') {
      statusSel.dataset.payActBound = '1';
      statusSel.addEventListener('change', function () {
        syncPayActionButtons(lastPayActionState);
      });
    }
    const isCancelled = Boolean(cfg.isCancelled || (statusSel && statusSel.value === 'cancelled'));
    const isPaidFull = billTotal > 0 && (billTotal - paySum) <= 0;
    const shouldDisable = isCancelled || isPaidFull;

    ['btnQuickPayDp50', 'btnQuickPayFull', 'btnAddPayRow', 'btnPayFooterAdd', 'btnFooterAddPay'].forEach(function (id) {
      const el = document.getElementById(id);
      if (el) {
        el.disabled = shouldDisable;
      }
    });
    const btnQris = document.getElementById('btnPayQrisAuto');
    if (btnQris) {
      btnQris.disabled = isCancelled || billTotal <= 0 || (billTotal - paySum) <= 0;
    }
  }

  function bindQuickPayButtons(opts) {
    const cfg = opts || {};
    const dpBtn = document.getElementById('btnQuickPayDp50');
    const fullBtn = document.getElementById('btnQuickPayFull');
    if (!dpBtn && !fullBtn) return;

    function applyPreset(kind) {
      const tbody = cfg.tbody || document.getElementById('payTableBody');
      if (!tbody) return;
      const billTotal = Math.max(0, Math.round(typeof cfg.getBillTotal === 'function' ? cfg.getBillTotal() : 0));
      if (billTotal <= 0) {
        const priceEl = document.getElementById('totalPriceDisplay') || document.getElementById('rental_price_display');
        if (priceEl && typeof priceEl.focus === 'function') priceEl.focus();
        return;
      }

      const allRows = Array.from(tbody.querySelectorAll('tr.pay-row'));
      let targetRow = null;
      for (let i = allRows.length - 1; i >= 0; i--) {
        const disp = allRows[i].querySelector('.pay-amt-display');
        if (disp && !disp.readOnly) {
          targetRow = allRows[i];
          break;
        }
      }

      if (targetRow) {
        const curVal = parseRp((targetRow.querySelector('.pay-amt-value') || {}).value || '0');
        let allSum = 0;
        allRows.forEach(function (tr) {
          allSum += parseRp((tr.querySelector('.pay-amt-value') || {}).value || '0');
        });
        if (cfg.isDetailMode && curVal > 0 && kind === 'full' && allSum < billTotal && typeof cfg.addRow === 'function') {
          targetRow = cfg.addRow();
        }
      } else if (typeof cfg.addRow === 'function') {
        targetRow = cfg.addRow();
      }
      if (!targetRow) return;

      let otherPaid = 0;
      tbody.querySelectorAll('tr.pay-row').forEach(function (tr) {
        if (tr === targetRow) return;
        otherPaid += parseRp((tr.querySelector('.pay-amt-value') || {}).value || '0');
      });

      const remaining = Math.max(0, Math.round(billTotal - otherPaid));
      const nextAmt = kind === 'dp50'
        ? Math.max(0, Math.min(Math.round(billTotal * 0.5), remaining))
        : remaining;

      const typeSel = targetRow.querySelector('.pay-type-select');
      if (typeSel) {
        typeSel.value = kind === 'dp50'
          ? 'Down Payment (DP)'
          : (otherPaid > 0 ? 'Pelunasan' : 'Pembayaran Penuh (Full)');
      }

      const hid = targetRow.querySelector('.pay-amt-value');
      const disp = targetRow.querySelector('.pay-amt-display');
      if (hid) hid.value = String(nextAmt);
      if (disp) disp.value = fmtRp(nextAmt) || '0';
      if (typeof cfg.recalc === 'function') cfg.recalc();
    }

    if (dpBtn && dpBtn.dataset.qpBound !== '1') {
      dpBtn.dataset.qpBound = '1';
      dpBtn.addEventListener('click', function () { applyPreset('dp50'); });
    }
    if (fullBtn && fullBtn.dataset.qpBound !== '1') {
      fullBtn.dataset.qpBound = '1';
      fullBtn.addEventListener('click', function () { applyPreset('full'); });
    }
  }

  function initQrisController(opts) {
    const cfg = opts || {};
    const qrisModalEl = document.getElementById('qrisAutoModal');
    const btnPayQrisAuto = document.getElementById('btnPayQrisAuto');
    const qrisStepForm = document.getElementById('qrisStepForm');
    const qrisStepShow = document.getElementById('qrisStepShow');
    const qrisCreateErr = document.getElementById('qrisCreateErr');
    const qrisUnsavedWarn = document.getElementById('qrisUnsavedPriceWarn');
    const qrisFormSisa = document.getElementById('qrisFormSisaText');
    const qrisPayTypeSel = document.getElementById('qrisPayType');
    const qrisProvSel = document.getElementById('qrisChannelProvider');
    const qrisAmtDisp = document.getElementById('qrisAmountDisplay');
    const qrisAmtVal = document.getElementById('qrisAmountValue');
    const btnGenQris = document.getElementById('btnGenerateQris');
    const qrisRemDisp = document.getElementById('qrisRemainingDisplay');
    const qrisLiveBadge = document.getElementById('qrisLiveSyncBadge');
    const qrisNewBanner = document.getElementById('qrisAutoNewRowBanner');
    const qrisNewMsg = document.getElementById('qrisAutoNewRowMsg');

    let qrisInvTotal = Number(cfg.invoiceTotal || 0);
    let qrisServerPaid = Number(cfg.paidTotal || 0);
    let qrisBookStat = String(cfg.bookingStatus || 'draft');
    let qrisHasPending = Boolean(cfg.hasPending);
    let qrisCurrentOrderId = '';
    let qrisCurrentPayWebUrl = '';
    let qrisModalPollTimer = null;
    let qrisBgPollTimer = null;
    let qrisCountdownTimer = null;
    let qrisPollInFlight = false;

    function stopModalTimers() {
      if (qrisModalPollTimer) { clearInterval(qrisModalPollTimer); qrisModalPollTimer = null; }
      if (qrisCountdownTimer) { clearInterval(qrisCountdownTimer); qrisCountdownTimer = null; }
    }

    function startCountdown(expiredTs) {
      if (qrisCountdownTimer) { clearInterval(qrisCountdownTimer); qrisCountdownTimer = null; }
      const cdEl = document.getElementById('qrisShowCountdown');
      if (!cdEl) return;
      if (!expiredTs) { cdEl.textContent = '±15 menit'; return; }
      function tick() {
        const left = Math.max(0, expiredTs - Math.floor(Date.now() / 1000));
        if (left <= 0) {
          cdEl.textContent = 'Kedaluwarsa';
          clearInterval(qrisCountdownTimer);
          qrisCountdownTimer = null;
          return;
        }
        const mm = String(Math.floor(left / 60)).padStart(2, '0');
        const ss = String(left % 60).padStart(2, '0');
        cdEl.textContent = mm + ':' + ss;
      }
      tick();
      qrisCountdownTimer = setInterval(tick, 1000);
    }

    function updateSummaryUi(data) {
      if (typeof data.invoice_total === 'number') qrisInvTotal = data.invoice_total;
      if (typeof data.paid_total === 'number') qrisServerPaid = data.paid_total;
      if (typeof data.has_pending === 'boolean') qrisHasPending = data.has_pending;
      if (data.booking_status) qrisBookStat = data.booking_status;

      const rem = Math.max(0, Math.round(qrisInvTotal - qrisServerPaid));
      if (cfg.paymentCtrl && typeof cfg.paymentCtrl.setInvoiceTotal === 'function') {
        cfg.paymentCtrl.setInvoiceTotal(qrisInvTotal);
      }
      if (cfg.paymentCtrl && typeof cfg.paymentCtrl.recalcPayTotals === 'function') {
        cfg.paymentCtrl.recalcPayTotals();
      } else if (qrisRemDisp) {
        qrisRemDisp.textContent = rem > 0 ? ('Rp ' + (fmtRp(rem) || '0')) : 'Lunas (Rp 0)';
        qrisRemDisp.className = rem > 0 ? 'fw-bold text-danger' : 'fw-bold text-success';
      }
      if (qrisFormSisa) qrisFormSisa.textContent = 'Rp ' + (fmtRp(rem) || '0');
      if (btnPayQrisAuto) btnPayQrisAuto.disabled = (qrisBookStat === 'cancelled' || rem <= 0);
      if (data.booking_status_badge && typeof cfg.onStatusBadge === 'function') {
        cfg.onStatusBadge(data.booking_status_badge);
      }
      refreshBgPoller();
    }

    async function pollQris(orderIdOpt) {
      if (qrisPollInFlight || !cfg.bookingId) return null;
      qrisPollInFlight = true;
      try {
        const fd = new FormData();
        fd.append('csrf_token', cfg.csrfToken || '');
        fd.append('act', 'poll');
        fd.append('booking_type', cfg.bookingType || 'travel');
        fd.append('booking_id', String(cfg.bookingId));
        if (orderIdOpt) fd.append('order_id', orderIdOpt);

        const fetchOpts = { method: 'POST', body: fd };
        if (typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function') {
          fetchOpts.signal = AbortSignal.timeout(10000);
        }
        const res = await fetch(cfg.appUrl + '/pages/rental/bookings/qris_ajax.php', fetchOpts);
        const data = await res.json();
        if (!res.ok || !data || !data.ok) return null;

        let added = 0;
        if (Array.isArray(data.payments) && cfg.paymentCtrl) {
          data.payments.forEach(function (p) {
            if (p.is_auto_qris && cfg.paymentCtrl.appendAutoQrisRow(p)) {
              added++;
            }
          });
        }
        updateSummaryUi(data);

        if (added > 0 && qrisNewBanner) {
          if (qrisNewMsg) {
            qrisNewMsg.textContent = added + ' pembayaran QRIS baru otomatis terverifikasi dan ditambahkan ke tabel!';
          }
          qrisNewBanner.classList.remove('d-none');
        }

        const stBadge = document.getElementById('qrisShowStatusBadge');
        if (orderIdOpt && data.order_status === 'PAID') {
          stopModalTimers();
          if (stBadge) {
            stBadge.className = 'badge bg-success text-white';
            stBadge.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Pembayaran Berhasil Diterima!';
          }
          setTimeout(function () {
            if (qrisModalEl && window.bootstrap && window.bootstrap.Modal) {
              const inst = window.bootstrap.Modal.getInstance(qrisModalEl);
              if (inst) inst.hide();
            }
          }, 1400);
        } else if (orderIdOpt && data.order_status === 'EXPIRED') {
          stopModalTimers();
          if (stBadge) {
            stBadge.className = 'badge bg-danger text-white';
            stBadge.innerHTML = '<i class="bi bi-x-circle me-1"></i>Kedaluwarsa';
          }
        }
        return data;
      } catch (e) {
        return null;
      } finally {
        qrisPollInFlight = false;
      }
    }

    function refreshBgPoller() {
      const payPane = document.getElementById('tab-payment');
      const tabActive = payPane && payPane.classList.contains('active');
      const shouldPoll = !document.hidden && !qrisCurrentOrderId && (qrisHasPending || tabActive);

      if (shouldPoll && !qrisBgPollTimer) {
        qrisBgPollTimer = setInterval(function () {
          if (!document.hidden) pollQris('');
        }, 6000);
      } else if (!shouldPoll && qrisBgPollTimer) {
        clearInterval(qrisBgPollTimer);
        qrisBgPollTimer = null;
      }

      if (qrisLiveBadge) {
        qrisLiveBadge.classList.toggle('d-none', !(qrisHasPending || tabActive));
      }
    }

    document.addEventListener('visibilitychange', refreshBgPoller);

    if (qrisAmtDisp && qrisAmtVal) {
      attachRp(qrisAmtDisp, qrisAmtVal);
    }

    document.querySelectorAll('.qris-preset-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        const preset = btn.getAttribute('data-qris-preset');
        const rem = Math.max(0, Math.round(qrisInvTotal - qrisServerPaid));
        let val = rem;
        if (preset === 'dp50') {
          val = Math.min(rem, Math.max(1, Math.round(qrisInvTotal * 0.5)));
          if (qrisPayTypeSel) qrisPayTypeSel.value = 'Down Payment (DP)';
        } else if (preset === 'dp30') {
          val = Math.min(rem, Math.max(1, Math.round(qrisInvTotal * 0.3)));
          if (qrisPayTypeSel) qrisPayTypeSel.value = 'Down Payment (DP)';
        } else if (qrisPayTypeSel) {
          qrisPayTypeSel.value = qrisServerPaid > 0 ? 'Pelunasan' : 'Pembayaran Penuh (Full)';
        }
        if (qrisAmtDisp) qrisAmtDisp.value = fmtRp(val) || '0';
        if (qrisAmtVal) qrisAmtVal.value = String(val);
      });
    });

    if (btnPayQrisAuto && qrisModalEl) {
      btnPayQrisAuto.addEventListener('click', function () {
        stopModalTimers();
        qrisCurrentOrderId = '';
        qrisCurrentPayWebUrl = '';
        if (qrisCreateErr) { qrisCreateErr.classList.add('d-none'); qrisCreateErr.textContent = ''; }
        if (qrisUnsavedWarn && typeof cfg.getLivePrice === 'function') {
          const liveP = parseRp(cfg.getLivePrice());
          qrisUnsavedWarn.classList.toggle('d-none', Math.abs(liveP - Math.round(qrisInvTotal)) <= 1);
        }
        const rem = Math.max(0, Math.round(qrisInvTotal - qrisServerPaid));
        if (qrisFormSisa) qrisFormSisa.textContent = 'Rp ' + (fmtRp(rem) || '0');
        if (qrisPayTypeSel) qrisPayTypeSel.value = qrisServerPaid > 0 ? 'Pelunasan' : 'Pembayaran Penuh (Full)';
        if (qrisAmtDisp) qrisAmtDisp.value = fmtRp(rem) || '0';
        if (qrisAmtVal) qrisAmtVal.value = String(rem);
        if (qrisStepForm) qrisStepForm.classList.remove('d-none');
        const qrisStepLoadOpen = document.getElementById('qrisStepLoading');
        if (qrisStepLoadOpen) qrisStepLoadOpen.classList.add('d-none');
        if (qrisStepShow) qrisStepShow.classList.add('d-none');
        if (window.bootstrap && window.bootstrap.Modal) {
          window.bootstrap.Modal.getOrCreateInstance(qrisModalEl).show();
        }
      });

      qrisModalEl.addEventListener('hidden.bs.modal', function () {
        stopModalTimers();
        qrisCurrentOrderId = '';
        const qrisStepLoadHide = document.getElementById('qrisStepLoading');
        if (qrisStepLoadHide) qrisStepLoadHide.classList.add('d-none');
        refreshBgPoller();
      });
    }

    if (btnGenQris) {
      btnGenQris.addEventListener('click', async function () {
        const amt = parseRp(qrisAmtVal ? qrisAmtVal.value : (qrisAmtDisp ? qrisAmtDisp.value : '0'));
        const pt = qrisPayTypeSel ? qrisPayTypeSel.value : 'Pelunasan';
        const prov = qrisProvSel ? qrisProvSel.value : '';
        const rem = Math.max(0, Math.round(qrisInvTotal - qrisServerPaid));

        if (qrisCreateErr) { qrisCreateErr.classList.add('d-none'); qrisCreateErr.textContent = ''; }
        if (rem <= 0 || amt <= 0 || amt > rem) {
          if (qrisCreateErr) {
            qrisCreateErr.textContent = rem <= 0
              ? 'Tagihan invoice ini sudah lunas.'
              : (amt <= 0 ? 'Masukkan nominal QRIS lebih dari Rp 0.' : 'Nominal QRIS (Rp ' + fmtRp(amt) + ') melebihi sisa tagihan (Rp ' + fmtRp(rem) + ').');
            qrisCreateErr.classList.remove('d-none');
          }
          return;
        }

        const qrisStepLoad = document.getElementById('qrisStepLoading');
        const qrisImgWrap  = document.getElementById('qrisImgWrap');
        btnGenQris.disabled = true;
        const origHtml = btnGenQris.innerHTML;
        if (window.vstLoader && window.vstLoader.setButtonLoading) {
          window.vstLoader.setButtonLoading(btnGenQris, 'Membuat QRIS…');
        } else {
          btnGenQris.innerHTML = '<span class="vst-btn-dot me-2" aria-hidden="true"></span>Membuat QRIS…';
        }
        if (qrisStepForm) qrisStepForm.classList.add('d-none');
        if (qrisStepLoad) qrisStepLoad.classList.remove('d-none');

        let qrisShown = false;
        try {
          const fd = new FormData();
          fd.append('csrf_token', cfg.csrfToken || '');
          fd.append('act', 'create');
          fd.append('booking_type', cfg.bookingType || 'travel');
          fd.append('booking_id', String(cfg.bookingId));
          fd.append('pay_type', pt);
          fd.append('amount', String(amt));
          if (prov) fd.append('provider', prov);

          const fetchOpts = { method: 'POST', body: fd };
          if (typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function') {
            fetchOpts.signal = AbortSignal.timeout(10000);
          }
          const res = await fetch(cfg.appUrl + '/pages/rental/bookings/qris_ajax.php', fetchOpts);
          const data = await res.json();
          if (!res.ok || !data || !data.ok) {
            throw new Error((data && data.error) || 'Gagal membuat transaksi QRIS.');
          }

          qrisCurrentOrderId = data.order_id || '';
          qrisCurrentPayWebUrl = data.pay_web_url || '';
          qrisHasPending = true;

          const imgEl = document.getElementById('qrisShowImg');
          if (imgEl) {
            const primarySrc = data.qris_data_uri || data.qris_image_url || data.fallback_qr_url || '';
            const fallbackSrc = data.qris_image_url || data.fallback_qr_url || '';
            if (qrisImgWrap) qrisImgWrap.classList.add('is-loading');
            const doneImg = function () { if (qrisImgWrap) qrisImgWrap.classList.remove('is-loading'); };
            imgEl.onload = doneImg;
            imgEl.onerror = function () {
              if (fallbackSrc && this.src !== fallbackSrc) {
                this.src = fallbackSrc;
              } else {
                doneImg();
              }
            };
            imgEl.src = primarySrc;
            if (imgEl.complete && imgEl.naturalWidth > 0) doneImg();
          }

          const setTxt = function (id, txt) { const e = document.getElementById(id); if (e) e.textContent = txt; };
          setTxt('qrisShowChannelBadge', data.channel_name || 'QRIS');
          setTxt('qrisShowOrderId', qrisCurrentOrderId);
          setTxt('qrisShowPayType', data.pay_type || pt);
          setTxt('qrisShowBill', 'Rp ' + (fmtRp(Math.round(Number(data.bill_amount || amt))) || '0'));

          const feeRow = document.getElementById('qrisShowFeeRow');
          const feeNum = Math.round(Number(data.fee || 0));
          if (feeRow) {
            feeRow.classList.toggle('d-none', feeNum <= 0);
            setTxt('qrisShowFee', 'Rp ' + (fmtRp(feeNum) || '0'));
          }
          const uniqRow = document.getElementById('qrisShowUniqueRow');
          const uniqNum = Math.round(Number(data.unique_code || 0));
          if (uniqRow) {
            uniqRow.classList.toggle('d-none', uniqNum <= 0);
            setTxt('qrisShowUnique', '+Rp ' + (fmtRp(uniqNum) || '0'));
          }
          setTxt('qrisShowTotal', 'Rp ' + (fmtRp(Math.round(Number(data.total_amount || amt))) || '0'));

          const stBadge = document.getElementById('qrisShowStatusBadge');
          if (stBadge) {
            stBadge.className = 'badge bg-warning-subtle text-warning-emphasis border';
            stBadge.innerHTML = '<span class="vst-live-dot vst-live-dot--warn me-1" role="status" aria-hidden="true"></span>Menunggu Pembayaran';
          }
          if (qrisStepLoad) qrisStepLoad.classList.add('d-none');
          if (qrisStepShow) qrisStepShow.classList.remove('d-none');
          qrisShown = true;
          startCountdown(data.expired_ts || null);
          qrisModalPollTimer = setInterval(function () { if (qrisCurrentOrderId) pollQris(qrisCurrentOrderId); }, 4000);
          refreshBgPoller();
        } catch (err) {
          if (qrisStepLoad) qrisStepLoad.classList.add('d-none');
          if (!qrisShown && qrisStepForm) qrisStepForm.classList.remove('d-none');
          if (qrisCreateErr) {
            qrisCreateErr.textContent = err.message || 'Terjadi kesalahan saat membuat QRIS.';
            qrisCreateErr.classList.remove('d-none');
          }
        } finally {
          if (window.vstLoader && window.vstLoader.clearButtonLoading) {
            window.vstLoader.clearButtonLoading(btnGenQris);
          } else {
            btnGenQris.innerHTML = origHtml;
          }
          btnGenQris.disabled = false;
        }
      });
    }

    const btnBack = document.getElementById('btnQrisBackToForm');
    if (btnBack) {
      btnBack.addEventListener('click', function () {
        stopModalTimers();
        qrisCurrentOrderId = '';
        const qrisStepLoadBack = document.getElementById('qrisStepLoading');
        if (qrisStepLoadBack) qrisStepLoadBack.classList.add('d-none');
        if (qrisStepShow) qrisStepShow.classList.add('d-none');
        if (qrisStepForm) qrisStepForm.classList.remove('d-none');
      });
    }

    const btnCheckNow = document.getElementById('btnCheckQrisNow');
    if (btnCheckNow) {
      btnCheckNow.addEventListener('click', async function () {
        if (!qrisCurrentOrderId) return;
        btnCheckNow.disabled = true;
        await pollQris(qrisCurrentOrderId);
        btnCheckNow.disabled = false;
      });
    }

    const btnCopy = document.getElementById('btnCopyQrisLink');
    if (btnCopy) {
      btnCopy.addEventListener('click', async function () {
        if (!qrisCurrentPayWebUrl) return;
        const orig = btnCopy.innerHTML;
        try {
          await navigator.clipboard.writeText(qrisCurrentPayWebUrl);
          btnCopy.innerHTML = '<i class="bi bi-check2 me-1"></i>Tersalin';
          setTimeout(function () { btnCopy.innerHTML = orig; }, 1800);
        } catch (e) {
          window.prompt('Salin tautan pembayaran QRIS berikut:', qrisCurrentPayWebUrl);
        }
      });
    }

    if (qrisHasPending) refreshBgPoller();
    return { refreshBgPoller: refreshBgPoller, pollQris: pollQris };
  }

  function initFormTabValidation(opts) {
    const cfg = opts || {};
    const form = cfg.formId ? document.getElementById(cfg.formId) : null;
    if (!form) return;

    function focusInvalidElement(el) {
      if (!el) return;
      const pane = el.closest('.tab-pane');
      if (pane && !pane.classList.contains('active')) {
        const btn = getTabButtonForPane(pane);
        if (btn && window.bootstrap && window.bootstrap.Tab) {
          window.bootstrap.Tab.getOrCreateInstance(btn).show();
        }
      }
      setTimeout(function () {
        if (el.tomselect) {
          try { el.tomselect.focus(); } catch (e) { }
        } else if (typeof el.focus === 'function') {
          try { el.focus(); } catch (e) { }
        }
      }, 60);
    }

    form.addEventListener('invalid', function (e) {
      focusInvalidElement(e.target);
    }, true);

    form.addEventListener('submit', function (e) {
      const reqEls = form.querySelectorAll('[required]');
      for (let i = 0; i < reqEls.length; i++) {
        const el = reqEls[i];
        if (el.disabled) continue;
        const v = String(getFieldVal(el) || '').trim();
        if (!v) {
          e.preventDefault();
          focusInvalidElement(el);
          if (typeof cfg.onValidationError === 'function') {
            cfg.onValidationError('Lengkapi seluruh kolom wajib pada tab Detail terlebih dahulu.');
          }
          return false;
        }
      }

      if (cfg.paymentCtrl) {
        const paySt = typeof cfg.paymentCtrl.getValidationState === 'function'
          ? cfg.paymentCtrl.getValidationState()
          : {
              paySum: cfg.paymentCtrl.getPaySum(),
              billTotal: typeof cfg.getBillTotal === 'function' ? parseRp(cfg.getBillTotal()) : 0,
              exceeded: false
            };
        if (typeof cfg.paymentCtrl.getValidationState !== 'function') {
          paySt.exceeded = paySt.billTotal > 0 ? (paySt.paySum > paySt.billTotal + 0.001) : (paySt.paySum > 0);
        }
        if (paySt.exceeded) {
          e.preventDefault();
          if (typeof cfg.paymentCtrl.recalcPayTotals === 'function') cfg.paymentCtrl.recalcPayTotals();
          showTabById('tab-payment');
          setTimeout(function () {
            let targetInp = null;
            document.querySelectorAll('#payTableBody tr.pay-row').forEach(function (tr) {
              if (targetInp) return;
              const disp = tr.querySelector('.pay-amt-display');
              const val = parseRp((tr.querySelector('.pay-amt-value') || {}).value || '0');
              if (disp && !disp.readOnly && val > 0) targetInp = disp;
            });
            if (targetInp) targetInp.focus();
            const overAlert = document.getElementById('payOverpayAlert');
            if (overAlert) overAlert.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }, 150);
          return false;
        }
      }

      if (typeof cfg.beforeSubmit === 'function') {
        const res = cfg.beforeSubmit();
        if (res && res.ok === false) {
          e.preventDefault();
          if (res.tabId) showTabById(res.tabId);
          if (res.focusEl) focusInvalidElement(res.focusEl);
          return false;
        }
      }
      return true;
    });
  }

  function initCategoryVehicleFilter(opts) {
    const cfg = opts || {};
    const catEl = cfg.categorySelectEl;
    if (!catEl) return;

    // Kategori Layanan tidak mengunci pilihan fisik kendaraan; tetap picu onChanged (regulasi/tarif).
    catEl.addEventListener('change', function () {
      if (typeof cfg.onChanged === 'function') cfg.onChanged();
    });
  }

  function initGeoCascade(opts) {
    const cfg = opts || {};
    const provEl = cfg.provinceEl;
    const cityEl = cfg.cityEl;
    const distEl = cfg.districtEl;

    function syncProvinceFromCity() {
      if (!provEl || !cityEl) return;
      const cityVal = String(getFieldVal(cityEl) || '');
      if (!cityVal) return;
      let pId = '';
      let pName = '';
      if (cityEl.tomselect && cityEl.tomselect.options && cityEl.tomselect.options[cityVal]) {
        const meta = cityEl.tomselect.options[cityVal];
        if (meta.province_id) pId = String(meta.province_id);
        if (meta.province_name) pName = String(meta.province_name);
      }
      if (!pId && cityEl.selectedIndex >= 0) {
        const opt = cityEl.options[cityEl.selectedIndex];
        if (opt && opt.dataset && opt.dataset.province) {
          pId = String(opt.dataset.province);
        }
      }
      if (!pId || String(getFieldVal(provEl) || '') === pId) return;
      if (provEl.tomselect && !provEl.tomselect.options[pId] && pName) {
        provEl.tomselect.addOption({ value: pId, id: pId, text: pName });
      }
      if (typeof window.setTsValueSilent === 'function') {
        window.setTsValueSilent(provEl, pId);
      } else {
        provEl.value = pId;
      }
    }

    async function reloadCities() {
      if (!cityEl || typeof window.setTsOptions !== 'function') return;
      const provVal = String(getFieldVal(provEl) || '');
      if (distEl) window.setTsOptions(distEl, [], '', '-- Pilih Kecamatan --');
      if (window.vstLoader && window.vstLoader.setFieldLoading) window.vstLoader.setFieldLoading(cityEl, true);
      try {
        let qs = provVal ? ('limit=100&province_id=' + encodeURIComponent(provVal)) : 'limit=50&all=1';
        if (cityEl.dataset && cityEl.dataset.tsWithProvince === '1') {
          qs += '&with_province=1';
        }
        const res = await fetch((cfg.appUrl || '') + '/pages/masters/cities/options.php?' + qs);
        const data = await res.json();
        window.setTsOptions(cityEl, data, '', '-- Pilih Kota/Kab --');
      } catch (e) { } finally {
        if (window.vstLoader && window.vstLoader.setFieldLoading) window.vstLoader.setFieldLoading(cityEl, false);
      }
    }

    async function reloadDistricts() {
      if (!distEl || typeof window.setTsOptions !== 'function') return;
      const cityVal = String(getFieldVal(cityEl) || '');
      if (!cityVal) {
        window.setTsOptions(distEl, [], '', '-- Pilih Kecamatan --');
        return;
      }
      if (window.vstLoader && window.vstLoader.setFieldLoading) window.vstLoader.setFieldLoading(distEl, true);
      try {
        const res = await fetch((cfg.appUrl || '') + '/pages/masters/districts/options.php?limit=100&city_id=' + encodeURIComponent(cityVal));
        const data = await res.json();
        window.setTsOptions(distEl, data, '', '-- Pilih Kecamatan --');
      } catch (e) { } finally {
        if (window.vstLoader && window.vstLoader.setFieldLoading) window.vstLoader.setFieldLoading(distEl, false);
      }
    }

    if (provEl) {
      provEl.addEventListener('change', function () {
        reloadCities();
        if (typeof cfg.onCityChange === 'function') cfg.onCityChange();
      });
    }
    if (cityEl) {
      cityEl.addEventListener('change', function () {
        syncProvinceFromCity();
        reloadDistricts();
        if (typeof cfg.onCityChange === 'function') cfg.onCityChange();
      });
    }
  }

  function initTravelRouteLookup(opts) {
    const cfg = opts || {};
    const serviceType = (cfg.serviceType === 'rental' || cfg.serviceType === 'travel') ? cfg.serviceType : 'travel';
    const startDateEl = cfg.startDateEl || null;
    const endDateEl = cfg.endDateEl || null;
    const durationEl = cfg.durationEl || null;
    const qtyEl = cfg.qtyEl || null;
    const pCityEl = cfg.pickupCityEl;
    const dCityEl = cfg.deliveryCityEl;
    const pDistEl = cfg.pickupDistrictEl || null;
    const dDistEl = cfg.deliveryDistrictEl || null;
    const catEl = cfg.categoryEl;
    const primEl = cfg.primaryPassengerEl || null;
    const extraEl = cfg.extraPassengersEl || null;
    const priceHint = cfg.hintEl;
    const btnApply = cfg.applyBtnEl;
    const priceDisp = cfg.priceDisplayEl;
    const priceVal = cfg.priceValueEl;
    const schedBox = cfg.scheduleContainerEl || null;
    const timeEl = cfg.timeInputEl || null;
    const routeCache = {};
    let routeReqSeq = 0;
    let lastMatchedRoute = null;
    let boundsWarnEl = null;

    if (priceHint && priceHint.parentNode) {
      boundsWarnEl = document.createElement('div');
      boundsWarnEl.className = 'text-danger small mt-1 d-none';
      priceHint.parentNode.insertBefore(boundsWarnEl, priceHint.nextSibling);
    }

    function syncScheduleHighlight() {
      if (!schedBox || !timeEl) return;
      const cur = String(timeEl.value || '').slice(0, 5);
      schedBox.querySelectorAll('.btn-route-slot').forEach(function (b) {
        const hit = b.getAttribute('data-slot') === cur;
        b.classList.toggle('btn-primary', hit);
        b.classList.toggle('btn-outline-primary', !hit);
      });
    }

    function renderSchedules(slots) {
      if (!schedBox) return;
      if (!Array.isArray(slots) || !slots.length) {
        schedBox.innerHTML = '';
        schedBox.classList.remove('d-flex');
        schedBox.classList.add('d-none');
        return;
      }
      const isRo = !timeEl || timeEl.readOnly || timeEl.disabled;
      let html = '<span class="small text-muted me-1">Jadwal Rute:</span>';
      slots.forEach(function (s) {
        html += '<button type="button" class="btn btn-sm btn-outline-primary font-monospace py-0 px-2 btn-route-slot" data-slot="' +
          escHtml(s) + '"' + (isRo ? ' disabled' : '') + '>' + escHtml(s) + '</button>';
      });
      schedBox.innerHTML = html;
      schedBox.classList.remove('d-none');
      schedBox.classList.add('d-flex');
      schedBox.querySelectorAll('.btn-route-slot').forEach(function (b) {
        b.addEventListener('click', function () {
          if (!timeEl || timeEl.readOnly || timeEl.disabled) return;
          timeEl.value = b.getAttribute('data-slot') || '';
          timeEl.dispatchEvent(new Event('change', { bubbles: true }));
          syncScheduleHighlight();
        });
      });
      syncScheduleHighlight();
    }

    if (timeEl && schedBox) {
      timeEl.addEventListener('change', syncScheduleHighlight);
      timeEl.addEventListener('input', syncScheduleHighlight);
    }

    function getPassengerCount() {
      const primVal = String(getFieldVal(primEl) || '');
      const rawExtra = getFieldVal(extraEl);
      const extArr = Array.isArray(rawExtra) ? rawExtra : (rawExtra ? [rawExtra] : []);
      const extCnt = extArr.filter(function (x) { return x && String(x) !== primVal; }).length;
      return Math.max(1, (primVal ? 1 : 0) + extCnt);
    }

    function getRentalDays() {
      const sRaw = startDateEl ? String(startDateEl.value || '').trim() : '';
      const eRaw = endDateEl ? String(endDateEl.value || '').trim() : '';
      if (/^\d{4}-\d{2}-\d{2}$/.test(sRaw) && /^\d{4}-\d{2}-\d{2}$/.test(eRaw)) {
        const sp = sRaw.split('-').map(Number);
        const ep = eRaw.split('-').map(Number);
        const sUtc = Date.UTC(sp[0], sp[1] - 1, sp[2]);
        const eUtc = Date.UTC(ep[0], ep[1] - 1, ep[2]);
        const diff = Math.floor((eUtc - sUtc) / 86400000) + 1;
        return Math.max(1, diff);
      }
      const dv = durationEl ? parseInt(durationEl.value || '1', 10) : 1;
      return (!isNaN(dv) && dv > 0) ? dv : 1;
    }

    function getPricingUnit(routeObj) {
      return (routeObj && routeObj.pricing_unit) ? String(routeObj.pricing_unit) : (serviceType === 'rental' ? 'per_day' : 'per_seat');
    }

    function getBillableQty(routeObj, passCount) {
      const u = getPricingUnit(routeObj);
      if (u === 'per_vehicle') return 1;
      if (u === 'per_day') return (startDateEl || endDateEl || durationEl) ? getRentalDays() : passCount;
      if (u === 'per_package' && qtyEl) {
        const qv = parseInt(qtyEl.value || '1', 10);
        return (!isNaN(qv) && qv > 0) ? qv : 1;
      }
      return passCount;
    }

    function getUnitQtyLabel(routeObj) {
      const u = getPricingUnit(routeObj);
      if (u === 'per_vehicle') return 'mobil';
      if (u === 'per_package') return 'paket';
      if (u === 'per_day') return 'hari';
      return 'penumpang';
    }

    function getRadiusExtra(routeObj) {
      if (!routeObj) return { pickup: 0, delivery: 0, total: 0 };
      const pExtra = Math.round(parseFloat(routeObj.pickup_district_extra) || 0);
      const dExtra = Math.round(parseFloat(routeObj.delivery_district_extra) || 0);
      return { pickup: pExtra, delivery: dExtra, total: pExtra + dExtra };
    }

    function validatePriceBounds() {
      const catVal = catEl ? (parseInt(getFieldVal(catEl) || '0', 10) || 0) : 0;
      const applicable = Boolean(lastMatchedRoute && (catVal === 0 || lastMatchedRoute.category_matched !== false));
      let msg = '';
      if (applicable && priceVal && (!priceDisp || !priceDisp.readOnly)) {
        const passCount = getPassengerCount();
        const billQty = getBillableQty(lastMatchedRoute, passCount);
        const qtyLbl = getUnitQtyLabel(lastMatchedRoute);
        const curVal = parseRp(priceVal.value);
        const minUnit = parseFloat(lastMatchedRoute.min_price) || 0;
        const maxUnit = parseFloat(lastMatchedRoute.max_price) || 0;
        const radEx = getRadiusExtra(lastMatchedRoute);
        const minTotal = minUnit > 0 ? (Math.round(billQty * minUnit) + radEx.total) : 0;
        const maxTotal = maxUnit > 0 ? (Math.round(billQty * maxUnit) + radEx.total) : 0;
        const radNote = radEx.total > 0 ? (' + radius Rp ' + (fmtRp(radEx.total) || '0')) : '';
        if (minTotal > 0 && curVal < minTotal) {
          msg = 'Di bawah Harga Min rute (' + billQty + ' ' + qtyLbl + ' x Rp ' + (fmtRp(Math.round(minUnit)) || '0') + radNote + ' = Rp ' + (fmtRp(minTotal) || '0') + ').';
        } else if (maxTotal > 0 && curVal > maxTotal) {
          msg = 'Melebihi Harga Maks rute (' + billQty + ' ' + qtyLbl + ' x Rp ' + (fmtRp(Math.round(maxUnit)) || '0') + radNote + ' = Rp ' + (fmtRp(maxTotal) || '0') + ').';
        }
      }
      if (priceDisp) priceDisp.classList.toggle('is-invalid', msg !== '');
      if (boundsWarnEl) {
        if (msg !== '') {
          boundsWarnEl.innerHTML = '<i class="bi bi-exclamation-octagon me-1"></i>' + escHtml(msg);
          boundsWarnEl.classList.remove('d-none');
        } else {
          boundsWarnEl.textContent = '';
          boundsWarnEl.classList.add('d-none');
        }
      }
      const isOk = msg === '';
      return { ok: isOk, valid: isOk, message: msg, focusEl: priceDisp };
    }

    function renderEstimate(matched, forceApply) {
      lastMatchedRoute = matched || null;
      renderSchedules(matched ? matched.schedules : null);
      if (!priceHint) return;
      if (!matched) {
        priceHint.textContent = '';
        priceHint.style.display = 'none';
        if (btnApply) btnApply.style.display = 'none';
        validatePriceBounds();
        return;
      }
      const passCount = getPassengerCount();
      const billQty = getBillableQty(matched, passCount);
      const qtyLbl = getUnitQtyLabel(matched);
      const unitPrice = parseFloat(matched.price) || 0;
      const minUnit = parseFloat(matched.min_price) || 0;
      const maxUnit = parseFloat(matched.max_price) || 0;
      const radEx = getRadiusExtra(matched);
      const estTotal = Math.round(billQty * unitPrice) + radEx.total;
      const minTotal = minUnit > 0 ? (Math.round(billQty * minUnit) + radEx.total) : 0;
      const maxTotal = maxUnit > 0 ? (Math.round(billQty * maxUnit) + radEx.total) : 0;

      const radParts = [];
      if (radEx.pickup > 0) radParts.push('Jemput +Rp ' + escHtml(fmtRp(radEx.pickup) || '0'));
      if (radEx.delivery > 0) radParts.push('Antar +Rp ' + escHtml(fmtRp(radEx.delivery) || '0'));
      const radiusExpr = radEx.total > 0 ? (' + radius Rp ' + escHtml(fmtRp(radEx.total) || '0')) : '';
      const radiusDetail = radParts.length ? (' <span class="text-muted">(' + radParts.join(', ') + ')</span>') : '';

      let boundsHtml = '';
      if (minTotal > 0 || maxTotal > 0) {
        const rangeParts = [];
        if (minTotal > 0) rangeParts.push('Min Rp ' + escHtml(fmtRp(minTotal) || '0'));
        if (maxTotal > 0) rangeParts.push('Maks Rp ' + escHtml(fmtRp(maxTotal) || '0'));
        boundsHtml = ' <span class="text-muted ms-1">&middot; Batas: ' + rangeParts.join(' &ndash; ') + '</span>';
      }
      const catVal = catEl ? (parseInt(getFieldVal(catEl) || '0', 10) || 0) : 0;
      const uncatNote = (catVal > 0 && matched.category_matched === false)
        ? ' <span class="text-muted">(tarif kategori terpilih belum diatur khusus di rute ini)</span>'
        : '';

      const outZones = [];
      if (pDistEl && parseInt(getFieldVal(pDistEl) || '0', 10) > 0 && matched.pickup_district_in_radius === false) {
        outZones.push('penjemputan');
      }
      if (dDistEl && parseInt(getFieldVal(dDistEl) || '0', 10) > 0 && matched.delivery_district_in_radius === false) {
        outZones.push('pengantaran');
      }
      const outZoneNote = outZones.length
        ? ' <span class="text-warning-emphasis ms-1"><i class="bi bi-info-circle me-1"></i>Kecamatan ' + escHtml(outZones.join(' & ')) + ' di luar daftar radius standar (biaya menyesuaikan).</span>'
        : '';

      priceHint.className = 'form-text small mt-1';
      priceHint.innerHTML = '<span class="text-primary fw-semibold"><i class="bi bi-calculator me-1"></i>Estimasi (' +
        escHtml(matched.name) + '): ' + billQty + ' ' + escHtml(qtyLbl) + ' &times; Rp ' + escHtml(fmtRp(Math.round(unitPrice)) || '0') +
        radiusExpr + ' = Rp ' + escHtml(fmtRp(estTotal) || '0') + '</span>' + radiusDetail + boundsHtml + uncatNote + outZoneNote;
      priceHint.style.display = 'block';
      if (btnApply) btnApply.style.display = 'inline-block';

      const curVal = priceVal ? parseRp(priceVal.value) : 0;
      const shouldSet = forceApply || (cfg.autoFillZero && curVal <= 0);
      if (shouldSet && priceVal && priceDisp && !priceDisp.readOnly) {
        priceVal.value = String(estTotal);
        priceDisp.value = fmtRp(estTotal) || '0';
        if (typeof cfg.onPriceApplied === 'function') cfg.onPriceApplied(estTotal);
      }
      validatePriceBounds();
    }

    function lookup(forceApply) {
      if (!pCityEl || !dCityEl) return;
      const pcVal = parseInt(getFieldVal(pCityEl) || '0', 10) || 0;
      const dcVal = parseInt(getFieldVal(dCityEl) || '0', 10) || 0;
      const pdVal = pDistEl ? (parseInt(getFieldVal(pDistEl) || '0', 10) || 0) : 0;
      const ddVal = dDistEl ? (parseInt(getFieldVal(dDistEl) || '0', 10) || 0) : 0;
      const catVal = catEl ? (parseInt(getFieldVal(catEl) || '0', 10) || 0) : 0;
      if (!pcVal || !dcVal || (serviceType === 'rental' && !catVal)) {
        lastMatchedRoute = null;
        renderSchedules(null);
        if (priceHint) priceHint.style.display = 'none';
        if (btnApply) btnApply.style.display = 'none';
        validatePriceBounds();
        return;
      }
      const key = serviceType + '-' + pcVal + '-' + dcVal + '-' + pdVal + '-' + ddVal + '-' + catVal;
      if (Object.prototype.hasOwnProperty.call(routeCache, key)) {
        renderEstimate(routeCache[key], forceApply);
        return;
      }
      const seq = ++routeReqSeq;
      const baseLookup = cfg.lookupUrl || ((cfg.appUrl || '') + '/pages/travel/rutes/lookup.php');
      const url = baseLookup + '?company_id=' + Number(cfg.companyId || 0) +
        '&service_type=' + encodeURIComponent(serviceType) +
        '&pickup_point_city_id=' + pcVal + '&delivery_point_city_id=' + dcVal +
        (pdVal > 0 ? '&pickup_point_district_id=' + pdVal : '') +
        (ddVal > 0 ? '&delivery_point_district_id=' + ddVal : '') +
        (catVal > 0 ? '&category_vehicle_id=' + catVal : '');
      fetch(url, { headers: { Accept: 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (res) {
          const matched = (res && res.ok) ? (res.route || null) : null;
          routeCache[key] = matched;
          if (seq !== routeReqSeq) return;
          renderEstimate(matched, forceApply);
        })
        .catch(function () { });
    }

    if (pDistEl) bindTsChange(pDistEl, function () { lookup(false); });
    if (dDistEl) bindTsChange(dDistEl, function () { lookup(false); });
    if (serviceType === 'rental' && catEl) {
      bindTsChange(catEl, function () { lookup(false); });
    }
    if (startDateEl) startDateEl.addEventListener('change', function () { lookup(false); });
    if (endDateEl) endDateEl.addEventListener('change', function () { lookup(false); });
    if (durationEl) {
      durationEl.addEventListener('input', function () { lookup(false); });
      durationEl.addEventListener('change', function () { lookup(false); });
    }
    if (qtyEl) {
      qtyEl.addEventListener('input', function () { renderEstimate(lastMatchedRoute, false); });
      qtyEl.addEventListener('change', function () { renderEstimate(lastMatchedRoute, false); });
    }

    if (priceDisp) priceDisp.addEventListener('input', validatePriceBounds);
    if (priceVal) priceVal.addEventListener('change', validatePriceBounds);

    if (btnApply) {
      btnApply.addEventListener('click', function (e) {
        e.preventDefault();
        lookup(true);
      });
    }

    return { lookup: lookup, validateBounds: validatePriceBounds };
  }

  function initQuickPassengerModal(opts) {
    const cfg = opts || {};
    const formEl = cfg.formId ? document.getElementById(cfg.formId) : null;
    if (!formEl) return;

    formEl.addEventListener('submit', async function (e) {
      e.preventDefault();
      const alertEl = cfg.alertId ? document.getElementById(cfg.alertId) : null;
      const btnSave = cfg.saveBtnId ? document.getElementById(cfg.saveBtnId) : null;
      const nameEl = cfg.nameInputId ? document.getElementById(cfg.nameInputId) : null;
      const phoneEl = cfg.phoneInputId ? document.getElementById(cfg.phoneInputId) : null;
      const emailEl = cfg.emailInputId ? document.getElementById(cfg.emailInputId) : null;

      if (alertEl) alertEl.classList.add('d-none');
      if (btnSave) btnSave.disabled = true;

      try {
        const fd = new FormData();
        fd.append('csrf_token', cfg.csrfToken || '');
        fd.append('company_id', String(cfg.companyId || 0));
        fd.append('name', nameEl ? nameEl.value : '');
        fd.append('phone_number', phoneEl ? phoneEl.value : '');
        fd.append('email', emailEl ? emailEl.value : '');

        const res = await fetch((cfg.appUrl || '') + '/pages/transport/passengers/quick_create.php', {
          method: 'POST',
          body: fd
        });
        const json = await res.json();
        if (!res.ok || !json || !json.ok || !json.data || !json.data.id) {
          throw new Error((json && json.error) || 'Gagal menambah pelanggan.');
        }
        const pd = json.data;
        const optObj = { value: String(pd.id), id: pd.id, text: pd.label || pd.name };

        const primSel = cfg.primarySelectEl;
        const extSel = cfg.extraSelectEl;
        [primSel, extSel].forEach(function (sel) {
          if (!sel) return;
          if (sel.tomselect) {
            sel.tomselect.addOption(optObj);
          } else {
            sel.add(new Option(optObj.text, optObj.value));
          }
        });

        if (primSel) {
          if (primSel.tomselect) primSel.tomselect.setValue(optObj.value);
          else primSel.value = optObj.value;
          primSel.dispatchEvent(new Event('change', { bubbles: true }));
        }

        formEl.reset();
        const modalEl = cfg.modalId ? document.getElementById(cfg.modalId) : null;
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
          window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        }
      } catch (err) {
        if (alertEl) {
          alertEl.textContent = err.message || 'Gagal menambah pelanggan.';
          alertEl.classList.remove('d-none');
        }
      } finally {
        if (btnSave) btnSave.disabled = false;
      }
    });
  }

  function initPassengerLastLocation(opts) {
    const cfg = opts || {};
    const passEl = cfg.passengerSelectEl;
    if (!passEl) return;

    const fieldWrap = passEl.closest('.rnt-field') || passEl.parentNode;
    let hintEl = fieldWrap ? fieldWrap.querySelector('.vst-pax-last-loc') : null;
    if (!hintEl && fieldWrap) {
      hintEl = document.createElement('div');
      hintEl.className = 'vst-pax-last-loc form-text small mt-1 d-none';
      fieldWrap.appendChild(hintEl);
    }

    let lastData = null;
    let lastPid = '';
    let reqSeq = 0;

    function setGeoField(el, val, label) {
      if (!el || !val) return;
      const sVal = String(val);
      if (el.tomselect) {
        if (!el.tomselect.options[sVal]) {
          el.tomselect.addOption({ value: sVal, id: sVal, text: label || sVal });
        }
        if (typeof window.setTsValueSilent === 'function') {
          window.setTsValueSilent(el, sVal);
        } else {
          el.tomselect.setValue(sVal, true);
        }
      } else {
        if (!Array.from(el.options || []).some(function (o) { return String(o.value) === sVal; })) {
          el.add(new Option(label || sVal, sVal));
        }
        el.value = sVal;
      }
    }

    function applySide(sideData, side) {
      if (!sideData) return;
      const provEl = side === 'pickup' ? cfg.pickupProvinceEl : cfg.deliveryProvinceEl;
      const cityEl = side === 'pickup' ? cfg.pickupCityEl : cfg.deliveryCityEl;
      const distEl = side === 'pickup' ? cfg.pickupDistrictEl : cfg.deliveryDistrictEl;
      const addrEl = side === 'pickup' ? cfg.pickupAddressEl : cfg.deliveryAddressEl;
      setGeoField(provEl, sideData.province_id, sideData.province_name);
      setGeoField(cityEl, sideData.city_id, sideData.city_name);
      setGeoField(distEl, sideData.district_id, sideData.district_name);
      if (addrEl && sideData.address) {
        addrEl.value = sideData.address;
      }
      if (typeof cfg.onApplied === 'function') cfg.onApplied();
    }

    function renderHint(autoFilledPickup) {
      if (!hintEl || !lastData || !lastData.found) return;
      const doc = escHtml(lastData.doc_no || '-');
      const pkOk = lastData.pickup && (lastData.pickup.district_id > 0 || lastData.pickup.address);
      const dlOk = lastData.delivery && (lastData.delivery.district_id > 0 || lastData.delivery.address);
      const parts = [];
      if (autoFilledPickup) {
        parts.push('<i class="bi bi-magic text-primary me-1"></i>Jemput diisi otomatis dari riwayat (<code>' + doc + '</code>)');
        if (dlOk) {
          parts.push('<button type="button" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none" data-pax-act="fill-delivery">Isi Tujuan Juga</button>');
        }
        if (pkOk || dlOk) {
          parts.push('<button type="button" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none" data-pax-act="swap">Tukar Jemput↔Tujuan</button>');
        }
      } else {
        parts.push('<i class="bi bi-clock-history text-secondary me-1"></i>Riwayat terakhir (<code>' + doc + '</code>):');
        if (pkOk) {
          parts.push('<button type="button" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none" data-pax-act="fill-pickup">Isi Jemput</button>');
        }
        if (dlOk) {
          parts.push('<button type="button" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none" data-pax-act="fill-delivery">Isi Tujuan</button>');
        }
      }
      hintEl.innerHTML = parts.join(' &middot; ');
      hintEl.classList.remove('d-none');
    }

    if (hintEl) {
      hintEl.addEventListener('click', function (ev) {
        const btn = ev.target.closest('[data-pax-act]');
        if (!btn || !lastData || !lastData.found) return;
        const act = btn.getAttribute('data-pax-act');
        if (act === 'fill-pickup') {
          applySide(lastData.pickup, 'pickup');
        } else if (act === 'fill-delivery') {
          applySide(lastData.delivery, 'delivery');
        } else if (act === 'swap') {
          applySide(lastData.delivery, 'pickup');
          applySide(lastData.pickup, 'delivery');
        }
      });
    }

    async function onPassengerChanged() {
      const pid = String(getFieldVal(passEl) || '');
      if (pid === lastPid) return;
      lastPid = pid;
      lastData = null;
      if (hintEl) {
        hintEl.classList.add('d-none');
        hintEl.innerHTML = '';
      }
      if (!pid || Number(pid) <= 0) return;

      const seq = ++reqSeq;
      if (hintEl) {
        hintEl.innerHTML = '<span class="vst-skel vst-skel-line mb-0" style="width:220px;height:14px"></span>';
        hintEl.classList.remove('d-none');
      }
      try {
        const url = (cfg.appUrl || '') + '/pages/transport/passengers/last_booking.php?passenger_id=' +
          encodeURIComponent(pid) + '&company_id=' + Number(cfg.companyId || 0) +
          '&type=' + encodeURIComponent(cfg.bookingType || 'travel');
        const res = await fetch(url, { credentials: 'same-origin' });
        if (!res.ok) {
          if (seq === reqSeq && hintEl) { hintEl.classList.add('d-none'); hintEl.innerHTML = ''; }
          return;
        }
        const json = await res.json();
        if (seq !== reqSeq || !json || !json.found) {
          if (seq === reqSeq && hintEl) { hintEl.classList.add('d-none'); hintEl.innerHTML = ''; }
          return;
        }
        lastData = json;

        const curPkCity = cfg.pickupCityEl ? String(getFieldVal(cfg.pickupCityEl) || '') : '';
        const curPkDist = cfg.pickupDistrictEl ? String(getFieldVal(cfg.pickupDistrictEl) || '') : '';
        const curPkAddr = cfg.pickupAddressEl ? String(cfg.pickupAddressEl.value || '').trim() : '';
        const pkAvail = json.pickup && (json.pickup.district_id > 0 || json.pickup.city_id > 0 || json.pickup.address);
        let autoFilled = false;
        if (!window.__vstAiApplying && !curPkCity && !curPkDist && !curPkAddr && pkAvail) {
          applySide(json.pickup, 'pickup');
          autoFilled = true;
        }
        renderHint(autoFilled);
      } catch (e) {
        if (seq === reqSeq && hintEl) { hintEl.classList.add('d-none'); hintEl.innerHTML = ''; }
      }
    }

    if (typeof window.bindTsChange === 'function') {
      window.bindTsChange(passEl, onPassengerChanged);
    } else {
      passEl.addEventListener('change', onPassengerChanged);
    }
  }

  function initAvailabilityChecker(opts) {
    const cfg = opts || {};
    const vehEl = cfg.vehicleSelectEl;
    const crewTbody = cfg.crewTableBodyId
      ? document.getElementById(cfg.crewTableBodyId)
      : document.getElementById('crewTableBody');

    let vehHintEl = null;
    if (vehEl) {
      const wrap = vehEl.closest('.rnt-field') || vehEl.parentNode;
      if (wrap) {
        vehHintEl = wrap.querySelector('.vst-veh-avail-hint');
        if (!vehHintEl) {
          vehHintEl = document.createElement('div');
          vehHintEl.className = 'vst-veh-avail-hint form-text small mt-1 d-none';
          const previewBox = wrap.querySelector('#vehicleDetailPreview');
          if (previewBox) {
            wrap.insertBefore(vehHintEl, previewBox);
          } else {
            wrap.appendChild(vehHintEl);
          }
        }
      }
    }

    let busyVehicles = {};
    let busyEmployees = {};
    let lastRangeKey = '';
    let reqSeq = 0;

    function getDates() {
      if (cfg.startDateEl) {
        const s = String(cfg.startDateEl.value || '').trim();
        const e = cfg.endDateEl ? String(cfg.endDateEl.value || '').trim() : s;
        return { start: s, end: e || s };
      }
      if (cfg.dateEl) {
        const d = String(cfg.dateEl.value || '').trim();
        return { start: d, end: d };
      }
      return { start: '', end: '' };
    }

    function stripAvailSuffix(txt) {
      return String(txt || '').replace(/\s+—\s+\[(?:Tersedia|Terpakai:[^\]]*)\]$/, '');
    }

    function decorateSelectOptions(sel, busyMap, isVehicle) {
      if (!sel) return;
      Array.from(sel.options || []).forEach(function (opt) {
        const val = String(opt.value || '');
        if (!val || Number(val) <= 0) return;
        const base = opt.dataset.baseText || stripAvailSuffix(opt.textContent);
        opt.dataset.baseText = base;
        const conflict = busyMap[val];
        const suffix = conflict
          ? (' — [Terpakai: ' + conflict.doc_no + (isVehicle && conflict.period ? ' (' + conflict.period + ')' : '') + ']')
          : ' — [Tersedia]';
        opt.textContent = base + suffix;
      });

      if (sel.tomselect && sel.tomselect.options) {
        const ts = sel.tomselect;
        Object.keys(ts.options).forEach(function (k) {
          if (!k || Number(k) <= 0) return;
          const o = ts.options[k];
          if (!o) return;
          const base = o._baseText || stripAvailSuffix(o.text || o.name || '');
          const conflict = busyMap[String(k)];
          const suffix = conflict
            ? (' — [Terpakai: ' + conflict.doc_no + (isVehicle && conflict.period ? ' (' + conflict.period + ')' : '') + ']')
            : ' — [Tersedia]';
          const nextText = base + suffix;
          const updated = Object.assign({}, o, {
            _baseText: base,
            text: nextText
          });
          if (updated.name !== undefined) updated.name = nextText;
          if (typeof ts.updateOption === 'function') {
            try {
              ts.updateOption(k, updated);
            } catch (e) {
              o._baseText = base;
              o.text = nextText;
              if (o.name !== undefined) o.name = nextText;
            }
          } else {
            o._baseText = base;
            o.text = nextText;
            if (o.name !== undefined) o.name = nextText;
          }
        });
        try {
          ts.refreshOptions(false);
        } catch (e) { }
      }
    }

    function renderVehicleStatus() {
      if (!vehHintEl) return;
      const dates = getDates();
      if (!dates.start) {
        vehHintEl.classList.add('d-none');
        return;
      }
      const curVid = vehEl ? String(getFieldVal(vehEl) || '') : '';
      const busyVehCount = Object.keys(busyVehicles).length;
      const busyEmpCount = Object.keys(busyEmployees).length;

      if (curVid && Number(curVid) > 0) {
        const conflict = busyVehicles[curVid];
        if (conflict) {
          vehHintEl.className = 'vst-veh-avail-hint alert alert-warning py-1 px-2 small mt-2 mb-0';
          vehHintEl.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>Jadwal Armada Bentrok:</strong> ' +
            'Terjadwal pada <code>' + escHtml(conflict.doc_no) + '</code> (' + escHtml(conflict.type_label || '') +
            ', ' + escHtml(conflict.period || '') +
            (conflict.passenger ? ' a.n ' + escHtml(conflict.passenger) : '') + ').';
          return;
        }
        vehHintEl.className = 'vst-veh-avail-hint form-text text-success small mt-1';
        vehHintEl.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Armada tersedia pada tanggal terpilih' +
          (busyVehCount > 0 ? ' <span class="text-muted">(' + busyVehCount + ' unit lain sedang terjadwal)</span>' : '') + '.';
        return;
      }

      vehHintEl.className = 'vst-veh-avail-hint form-text text-muted small mt-1';
      vehHintEl.innerHTML = '<i class="bi bi-calendar2-check text-primary me-1"></i>Ketersediaan jadwal (' +
        escHtml(dates.start) + (dates.end && dates.end !== dates.start ? ' s/d ' + escHtml(dates.end) : '') + '): ' +
        (busyVehCount > 0
          ? ('<strong>' + busyVehCount + '</strong> armada &amp; <strong>' + busyEmpCount + '</strong> kru sudah terjadwal, unit lain <strong>[Tersedia]</strong>.')
          : '<span class="text-success fw-semibold">Seluruh armada &amp; kru tersedia.</span>');
    }

    function renderCrewRowStatus(sel) {
      if (!sel) return;
      const cell = sel.closest('td') || sel.parentNode;
      if (!cell) return;
      let warnEl = cell.querySelector('.vst-crew-avail-warn');
      const eid = String(getFieldVal(sel) || '');
      const conflict = (eid && Number(eid) > 0) ? busyEmployees[eid] : null;
      if (!conflict) {
        if (warnEl) warnEl.classList.add('d-none');
        return;
      }
      if (!warnEl) {
        warnEl = document.createElement('div');
        warnEl.className = 'vst-crew-avail-warn text-warning-emphasis small mt-1';
        cell.appendChild(warnEl);
      }
      warnEl.innerHTML = '<i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>Terjadwal di <code>' +
        escHtml(conflict.doc_no) + '</code> (' + escHtml(conflict.type_label || '') + ' ' + escHtml(conflict.period || '') + ')';
      warnEl.classList.remove('d-none');
    }

    function syncAllCrewSelects() {
      if (!crewTbody) return;
      crewTbody.querySelectorAll('.crew-emp-select').forEach(function (sel) {
        decorateSelectOptions(sel, busyEmployees, false);
        renderCrewRowStatus(sel);
        if (sel.dataset.availBound !== '1') {
          sel.dataset.availBound = '1';
          if (typeof window.bindTsChange === 'function') {
            window.bindTsChange(sel, function () {
              decorateSelectOptions(sel, busyEmployees, false);
              renderCrewRowStatus(sel);
            });
          } else {
            sel.addEventListener('change', function () { renderCrewRowStatus(sel); });
          }
        }
        if (sel.tomselect && sel.dataset.availLoadBound !== '1') {
          sel.dataset.availLoadBound = '1';
          sel.tomselect.on('load', function () {
            decorateSelectOptions(sel, busyEmployees, false);
          });
        }
      });
    }

    async function refreshAvailability(force) {
      const dates = getDates();
      if (!dates.start || !/^\d{4}-\d{2}-\d{2}$/.test(dates.start)) return;
      const end = (dates.end && /^\d{4}-\d{2}-\d{2}$/.test(dates.end) && dates.end >= dates.start) ? dates.end : dates.start;
      const key = dates.start + ':' + end;
      if (!force && key === lastRangeKey) {
        renderVehicleStatus();
        syncAllCrewSelects();
        return;
      }
      lastRangeKey = key;
      const seq = ++reqSeq;
      if (window.vstLoader && window.vstLoader.setFieldLoading && vehEl) {
        window.vstLoader.setFieldLoading(vehEl, true);
      }
      try {
        const url = (cfg.appUrl || '') + '/pages/transport/availability_check.php?company_id=' + Number(cfg.companyId || 0) +
          '&booking_type=' + encodeURIComponent(cfg.bookingType || 'travel') +
          '&exclude_booking_id=' + Number(cfg.excludeBookingId || 0) +
          '&start_date=' + encodeURIComponent(dates.start) +
          '&end_date=' + encodeURIComponent(end);
        const res = await fetch(url, { credentials: 'same-origin' });
        if (!res.ok) return;
        const json = await res.json();
        if (seq !== reqSeq || !json || !json.ok) return;
        busyVehicles = json.busy_vehicles || {};
        busyEmployees = json.busy_employees || {};
        decorateSelectOptions(vehEl, busyVehicles, true);
        renderVehicleStatus();
        syncAllCrewSelects();
      } catch (e) { } finally {
        if (window.vstLoader && window.vstLoader.setFieldLoading && vehEl && seq === reqSeq) {
          window.vstLoader.setFieldLoading(vehEl, false);
        }
      }
    }

    [cfg.dateEl, cfg.startDateEl, cfg.endDateEl, cfg.durationEl].forEach(function (el) {
      if (!el) return;
      el.addEventListener('change', function () { setTimeout(function () { refreshAvailability(false); }, 40); });
      el.addEventListener('input', function () { setTimeout(function () { refreshAvailability(false); }, 40); });
    });

    if (vehEl) {
      if (typeof window.bindTsChange === 'function') {
        window.bindTsChange(vehEl, function () {
          decorateSelectOptions(vehEl, busyVehicles, true);
          renderVehicleStatus();
        });
      } else {
        vehEl.addEventListener('change', renderVehicleStatus);
      }
      if (vehEl.tomselect) {
        vehEl.tomselect.on('load', function () {
          decorateSelectOptions(vehEl, busyVehicles, true);
        });
      }
    }

    if (crewTbody && typeof MutationObserver !== 'undefined') {
      const obs = new MutationObserver(function () {
        syncAllCrewSelects();
        setTimeout(syncAllCrewSelects, 60);
      });
      obs.observe(crewTbody, { childList: true, subtree: false });
    }

    setTimeout(function () { refreshAvailability(true); }, 120);
    return { refresh: function () { refreshAvailability(true); } };
  }

  function initQuickNoteChips(opts) {
    const cfg = opts || {};
    const noteEl = cfg.textareaEl ||
      (cfg.formId ? document.querySelector('#' + cfg.formId + ' textarea[name="note"]') : null) ||
      document.querySelector('textarea[name="note"]');
    if (!noteEl || noteEl.readOnly || noteEl.disabled) return;
    if (noteEl.parentNode && noteEl.parentNode.querySelector('.vst-quick-note-chips')) return;

    const presets = cfg.bookingType === 'rental'
      ? [
          { label: '+ All-In (BBM, Tol, Parkir)', text: 'Harga sewa All-In termasuk BBM, tol, dan parkir.' },
          { label: '+ Belum Termasuk BBM & Tol', text: 'Harga sewa belum termasuk BBM, tol, parkir, dan makan sopir.' },
          { label: '+ Dengan Sopir (Include Driver)', text: 'Layanan sewa dengan sopir (Include Driver).' },
          { label: '+ Lepas Kunci', text: 'Layanan sewa lepas kunci (syarat & dokumen lengkap).' },
          { label: '+ Standby Tepat Waktu', text: 'Unit mohon bersih & standby 30 menit sebelum jam penjemputan.' },
          { label: '+ Tagihan Invoice Korporat', text: 'Pembayaran tagihan via Invoice Korporat.' }
        ]
      : [
          { label: '+ Jemput Tepat Waktu', text: 'Mohon jemput tepat waktu sesuai titik penjemputan.' },
          { label: '+ Bagasi Besar / Kardus', text: 'Penumpang membawa bagasi besar/kardus tambahan.' },
          { label: '+ Request Kursi Depan/Tengah', text: 'Request posisi duduk kursi depan/tengah.' },
          { label: '+ Anak / Lansia', text: 'Ada penumpang anak-anak/lansia, mohon dibantu saat naik-turun.' },
          { label: '+ Titip Paket / Dokumen', text: 'Sekalian titip paket/dokumen.' },
          { label: '+ Tagihan Invoice Korporat', text: 'Pembayaran tagihan via Invoice Korporat.' }
        ];

    const bar = document.createElement('div');
    bar.className = 'vst-quick-note-chips d-flex flex-wrap align-items-center gap-1 mb-2';
    bar.innerHTML = '<span class="small text-muted me-1"><i class="bi bi-lightning-charge-fill text-warning me-1"></i>Template Cepat:</span>' +
      presets.map(function (p, idx) {
        return '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 vst-note-chip" data-chip-idx="' + idx + '" data-note-snippet="' + escHtml(p.text) + '">' +
          escHtml(p.label) + '</button>';
      }).join('') +
      '<button type="button" class="btn btn-sm btn-link text-muted text-decoration-none py-0 px-1 ms-auto vst-note-clear" title="Kosongkan catatan">Bersihkan</button>';

    noteEl.parentNode.insertBefore(bar, noteEl);

    function syncChipStates() {
      const cur = String(noteEl.value || '');
      bar.querySelectorAll('.vst-note-chip').forEach(function (btn) {
        const snip = btn.getAttribute('data-note-snippet') || '';
        const active = snip !== '' && cur.indexOf(snip) !== -1;
        btn.classList.toggle('btn-primary', active);
        btn.classList.toggle('text-white', active);
        btn.classList.toggle('btn-outline-secondary', !active);
      });
    }

    bar.addEventListener('click', function (ev) {
      const chip = ev.target.closest('.vst-note-chip');
      if (chip) {
        const snip = chip.getAttribute('data-note-snippet') || '';
        if (!snip) return;
        const cur = String(noteEl.value || '').trim();
        if (cur.indexOf(snip) === -1) {
          noteEl.value = cur ? (cur + '\n' + snip) : snip;
        } else {
          // Klik ulang chip yang sudah aktif akan melepas kalimat tersebut
          const lines = cur.split(/\r?\n/).filter(function (line) { return line.trim() !== snip.trim(); });
          noteEl.value = lines.join('\n').trim();
        }
        noteEl.dispatchEvent(new Event('input', { bubbles: true }));
        noteEl.dispatchEvent(new Event('change', { bubbles: true }));
        syncChipStates();
        return;
      }
      const clr = ev.target.closest('.vst-note-clear');
      if (clr) {
        noteEl.value = '';
        noteEl.dispatchEvent(new Event('input', { bubbles: true }));
        noteEl.dispatchEvent(new Event('change', { bubbles: true }));
        syncChipStates();
      }
    });

    noteEl.addEventListener('input', syncChipStates);
    noteEl.addEventListener('change', syncChipStates);
    syncChipStates();
  }

  window.BookingErp = {
    escHtml: escHtml,
    parseRp: parseRp,
    fmtRp: fmtRp,
    initFlatpickr: initFlatpickrEl,
    initTabs: initTabs,
    bindTimeBadge: bindTimeBadge,
    initVehiclePreview: initVehiclePreview,
    initCrewTab: initCrewTab,
    initPaymentTab: initPaymentTab,
    syncPayActionButtons: syncPayActionButtons,
    bindQuickPayButtons: bindQuickPayButtons,
    initQrisController: initQrisController,
    initFormTabValidation: initFormTabValidation,
    initCategoryVehicleFilter: initCategoryVehicleFilter,
    initGeoCascade: initGeoCascade,
    initTravelRouteLookup: initTravelRouteLookup,
    initPassengerLastLocation: initPassengerLastLocation,
    initAvailabilityChecker: initAvailabilityChecker,
    initQuickNoteChips: initQuickNoteChips,
    initQuickPassengerModal: initQuickPassengerModal
  };
})(window, document);
