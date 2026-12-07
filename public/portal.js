// ==========================================================
//  TECH McRAE — EMPLOYEE PORTAL
//  Reads server config from window.PORTAL (set in the blade)
// ==========================================================
(function () {
  const CFG = window.PORTAL || {};
  const TZ  = 'Asia/Jakarta';

  // ----------------------------------------------------------
  //  Helpers
  // ----------------------------------------------------------
  const $  = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));

  function wibParts() {
    const f = new Intl.DateTimeFormat('en-GB', {
      timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false
    }).formatToParts(new Date());
    const get = t => f.find(p => p.type === t)?.value || '00';
    return { h: get('hour'), m: get('minute'), s: get('second') };
  }
  function wibDateStr() {
    return new Intl.DateTimeFormat('en-GB', {
      timeZone: TZ, weekday: 'long', day: 'numeric', month: 'short', year: 'numeric'
    }).format(new Date());
  }
  function fmtHMS(ms) {
    if (ms < 0) ms = 0;
    const t = Math.floor(ms / 1000);
    const h = Math.floor(t / 3600);
    const m = Math.floor((t % 3600) / 60);
    const s = t % 60;
    const p = n => String(n).padStart(2, '0');
    return `${p(h)}:${p(m)}:${p(s)}`;
  }

  // ----------------------------------------------------------
  //  Live header date + big clock
  // ----------------------------------------------------------
  function tickClock() {
    const { h, m } = wibParts();
    const big = $('#bigClock');
    if (big) big.firstChild.nodeValue = `${h}:${m}`;
    const dt = $('#headerDate');
    if (dt) dt.textContent = wibDateStr();
    const dtm = $('#headerDateMirror');
    if (dtm) dtm.textContent = wibDateStr();
    const ci = $('#ciNow');
    if (ci) ci.textContent = `${h}:${m}`;
  }

  // ----------------------------------------------------------
  //  Worked timer (only when clocked-in) + expected-out tick
  // ----------------------------------------------------------
  function tickWorked() {
    if (CFG.state !== 'clocked_in' || !CFG.checkInEpochMs) return;
    const workedEl = $('#workedValue');
    if (workedEl) workedEl.textContent = fmtHMS(Date.now() - CFG.checkInEpochMs);

    // expected-out checkmark vs cross
    const eo = $('#expectedIcon');
    if (eo && CFG.expectedEpochMs) {
      const reached = Date.now() >= CFG.expectedEpochMs;
      eo.textContent = reached ? 'check' : 'close';
      eo.className = 'material-symbols-rounded ' + (reached ? 'eo-ok' : 'eo-no');
    }
  }

  setInterval(() => { tickClock(); tickWorked(); }, 1000);
  tickClock(); tickWorked();

  // ----------------------------------------------------------
  //  FACE CAMERA — enrollment, clock in, clock out
  // ----------------------------------------------------------
  var FaceCam = (function () {
    const FACE   = CFG.face || {};
    const OFFICE = CFG.office || {};
    const csrf   = $('meta[name="csrf-token"]')?.content || '';
    const sleep  = ms => new Promise(r => setTimeout(r, ms));
    const IDLE   = ['face', 'Position your face inside the oval'];

    let stream = null;
    let geo    = null;
    let busy   = false;

    function els(modal) {
      return {
        box:   modal.querySelector('[data-camera]'),
        video: modal.querySelector('.cm-video'),
        icon:  modal.querySelector('.cm-cam-icon'),
        text:  modal.querySelector('.cm-cam-text'),
        error: modal.querySelector('[data-camera-error]'),
        loc:   modal.querySelector('[data-location]'),
        btn:   modal.querySelector('form[data-face-action] .btn-confirm'),
      };
    }

    function prompt(modal, icon, text, state) {
      const e = els(modal);
      if (e.icon) e.icon.textContent = icon;
      if (e.text) e.text.textContent = text;
      if (e.box) {
        e.box.classList.remove('is-live', 'is-turn', 'is-busy');
        if (state) e.box.classList.add(state);
      }
    }

    function error(modal, msg) {
      const e = els(modal);
      if (e.error) e.error.textContent = msg || '';
    }

    function flash(modal) {
      const box = els(modal).box;
      if (!box) return;
      box.classList.remove('is-flash');
      void box.offsetWidth;
      box.classList.add('is-flash');
    }

    async function start(modal) {
      const e = els(modal);
      error(modal, '');
      if (e.btn) e.btn.disabled = true;

      if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
        prompt(modal, 'no_photography', 'Camera unavailable');
        error(modal, 'The camera needs HTTPS. Open the portal through the ngrok link or http://localhost.');
        return;
      }
      try {
        stream = stream || await navigator.mediaDevices.getUserMedia({
          video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
          audio: false
        });
        e.video.srcObject = stream;
        await e.video.play().catch(() => {});
        prompt(modal, IDLE[0], IDLE[1], 'is-live');
        if (e.btn) e.btn.disabled = false;
      } catch (err) {
        prompt(modal, 'no_photography', 'Camera blocked');
        error(modal, 'Allow camera access in your browser, then reopen this window.');
      }
    }

    function stop() {
      if (stream) stream.getTracks().forEach(t => t.stop());
      stream = null;
      $$('.cm-video').forEach(v => { v.srcObject = null; });
    }

    function grab(video) {
      const w = video.videoWidth || 640;
      const h = video.videoHeight || 480;
      const k = Math.min(1, 640 / Math.max(w, h));
      const c = document.createElement('canvas');
      c.width = Math.round(w * k);
      c.height = Math.round(h * k);
      c.getContext('2d').drawImage(video, 0, 0, c.width, c.height);
      return new Promise(res => c.toBlob(res, 'image/jpeg', 0.9));
    }

    function distanceM(lat1, lng1, lat2, lng2) {
      const r = 6371000, rad = d => d * Math.PI / 180;
      const a = Math.sin(rad(lat2 - lat1) / 2) ** 2 +
                Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(rad(lng2 - lng1) / 2) ** 2;
      return 2 * r * Math.asin(Math.min(1, Math.sqrt(a)));
    }
    const fmtDist = d => d < 1000 ? `${d} m` : `${(d / 1000).toFixed(1)} km`;

    function locate(modal) {
      const chip = els(modal).loc;
      const set = (cls, icon, text) => {
        if (!chip) return;
        chip.className = 'cm-loc ' + cls;
        chip.querySelector('.material-symbols-rounded').textContent = icon;
        chip.querySelector('.cm-loc-text').textContent = text;
      };

      geo = null;
      if (!navigator.geolocation) {
        set('bad', 'location_off', 'Location is not supported by this browser');
        return;
      }
      set('', 'location_searching', 'Getting your location…');
      navigator.geolocation.getCurrentPosition(pos => {
        geo = { lat: pos.coords.latitude, lng: pos.coords.longitude, accuracy: pos.coords.accuracy };
        const d = Math.round(distanceM(geo.lat, geo.lng, OFFICE.lat, OFFICE.lng));
        const near = d <= OFFICE.radius;
        set(near ? 'ok' : 'warn', near ? 'where_to_vote' : 'location_on',
            `${fmtDist(d)} from the office · accuracy ±${Math.round(geo.accuracy)} m`);
      }, () => {
        set('bad', 'location_off', 'Location is off. It is required for Work From Office.');
      }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 });
    }

    async function call(url, opts) {
      const res = await fetch(url, Object.assign({
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'X-CSRF-TOKEN': csrf,
          'X-Requested-With': 'XMLHttpRequest',
          'ngrok-skip-browser-warning': '1'
        }
      }, opts));

      let data = {};
      try { data = await res.json(); } catch (_) {}

      if (!res.ok) {
        const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
        if (res.status === 419) throw new Error('Session expired. Refresh the page and try again.');
        throw new Error(first || data.message || `Request failed (${res.status}).`);
      }
      return data;
    }

    async function run(modal, form) {
      if (busy) return;
      busy = true;

      const e = els(modal);
      const action = form.dataset.faceAction;
      const fronts = action === 'enroll' ? (FACE.enrollFrames || 3) : 1;
      const url = { 'clock-in': FACE.clockInUrl, 'clock-out': FACE.clockOutUrl, 'enroll': FACE.enrollUrl }[action];
      if (e.btn) e.btn.disabled = true;
      error(modal, '');

      try {
        const ch = await call(FACE.challengeUrl, { method: 'GET' });

        for (let i = 3; i >= 1; i--) {
          prompt(modal, 'center_focus_strong', `Look straight at the camera · ${i}`, 'is-live');
          await sleep(800);
        }
        const frames = [];
        for (let i = 0; i < fronts; i++) {
          frames.push(await grab(e.video));
          flash(modal);
          await sleep(400);
        }

        const left = ch.direction === 'left';
        prompt(modal, left ? 'arrow_back' : 'arrow_forward', `Now turn your head ${left ? 'left' : 'right'}`, 'is-turn');
        await sleep(2000);
        frames.push(await grab(e.video));
        flash(modal);

        prompt(modal, 'hourglass_top', 'Verifying…', 'is-busy');

        const fd = new FormData(form);
        fd.append('nonce', ch.nonce);
        frames.forEach((blob, i) => fd.append('frames[]', blob, `frame${i}.jpg`));
        if (geo) {
          fd.append('lat', geo.lat);
          fd.append('lng', geo.lng);
          fd.append('accuracy', geo.accuracy);
        }

        const res = await call(url, { method: 'POST', body: fd });
        const next = {
          success_clock_in: 'successClockInModal',
          success_clock_out: 'successClockOutModal',
          success_enroll: 'successEnrollModal'
        }[res.modal];

        busy = false;
        closeModal(modal);
        if (next) openModal(next);
      } catch (err) {
        prompt(modal, IDLE[0], IDLE[1], 'is-live');
        error(modal, err.message || 'Something went wrong. Please try again.');
        if (e.btn) e.btn.disabled = false;
      } finally {
        busy = false;
        if (!modal.classList.contains('open')) stop();
      }
    }

    $$('form[data-face-action]').forEach(form => {
      form.addEventListener('submit', ev => {
        ev.preventDefault();
        run(form.closest('.modal-overlay'), form);
      });
    });

    return {
      open(modal) {
        start(modal);
        if (modal.querySelector('form[data-face-action]')?.dataset.faceAction !== 'enroll') locate(modal);
      },
      close()      { if (!busy) stop(); }
    };
  })();

  // ----------------------------------------------------------
  //  Generic modal open / close
  // ----------------------------------------------------------
  function openModal(id) {
    const el = $('#' + id);
    if (!el) return;
    el.classList.add('open');
    if (el.querySelector('[data-camera]')) FaceCam.open(el);
  }
  function closeModal(el) {
    if (!el) return;
    el.classList.remove('open');
    if (el.querySelector('[data-camera]')) FaceCam.close(el);
  }
  
  $$('[data-open-modal]').forEach(btn =>
    btn.addEventListener('click', () => openModal(btn.dataset.openModal)));

  $$('[data-close-modal]').forEach(btn =>
    btn.addEventListener('click', () => closeModal(btn.closest('.modal-overlay'))));

  $$('.modal-overlay').forEach(ov =>
    ov.addEventListener('click', e => { if (e.target === ov) closeModal(ov); }));

  // ----------------------------------------------------------
  //  CLOCK-IN modal — WFO / WFH selection + live banner clock
  // ----------------------------------------------------------
  const ciTypeInput = $('#ciType');
  $$('#clockInModal .cm-choice').forEach(choice => {
    choice.addEventListener('click', () => {
      $$('#clockInModal .cm-choice').forEach(c => c.classList.remove('selected'));
      choice.classList.add('selected');
      if (ciTypeInput) ciTypeInput.value = choice.dataset.type;
    });
  });

  // ----------------------------------------------------------
  //  CLOCK-OUT modal — live "now" + worked today
  // ----------------------------------------------------------
  function tickClockOutModal() {
    const modal = $('#clockOutModal');
    if (!modal || !modal.classList.contains('open')) return;
    const { h, m } = wibParts();
    const nowEl = $('#coNow');
    if (nowEl) nowEl.textContent = `${h}:${m}`;
    const nowEl2 = $('#coNow2');
    if (nowEl2) nowEl2.textContent = `${h}:${m}`;
    const coWorked = $('#coWorked');
    if (coWorked && CFG.checkInEpochMs) coWorked.textContent = fmtHMS(Date.now() - CFG.checkInEpochMs);
  }
  setInterval(tickClockOutModal, 1000);

  // ----------------------------------------------------------
  //  REQUEST-LEAVE modal — type select (opacity), live day count
  // ----------------------------------------------------------
  const rlTypeInput = $('#rlTypeId');
  const rlFrom = $('#rlFrom');
  const rlTo   = $('#rlTo');
  const rlDays = $('#rlDays');
  const rlConfirm = $('#rlConfirm');
  const rlError = $('#rlError');
  
  const rlCards = Array.from(document.querySelectorAll('#requestLeaveModal .rl-bal'));

  function getDays() {
    if (!rlFrom.value || !rlTo.value) return 0;
    const diff = Math.round((new Date(rlTo.value) - new Date(rlFrom.value)) / 86400000) + 1;
    return diff > 0 ? diff : 0;
  }

  function leaveProblem() {
    const card = rlCards.find(c => c.classList.contains('selected'));
    const days = getDays();

    if (rlFrom.value && rlTo.value && new Date(rlTo.value) < new Date(rlFrom.value)) {
      return 'End date must be on or after the start date.';
    }
    if (card && days > parseInt(card.dataset.remaining, 10)) {
      return `You requested ${days} day(s) but only have ${card.dataset.remaining} day(s) of ${card.dataset.name} Leave left.`;
    }
    return '';
  }

    function showLeaveError(msg) {
    const txt = $('#errorLeaveText');
    if (txt) txt.textContent = msg;
    if (rlError) rlError.textContent = msg;
    openModal('errorLeaveModal');
  }

  function refreshLeave() {
    if (rlDays) rlDays.textContent = getDays();
    if (rlError) rlError.textContent = leaveProblem();
  }

  rlCards.forEach(card => {
    card.addEventListener('click', () => {
      rlCards.forEach(c => c.classList.remove('selected'));
      card.classList.add('selected');
      if (rlTypeInput) rlTypeInput.value = card.dataset.typeId;
      refreshLeave();
    });
  });

  const preselected = rlCards.find(c => c.dataset.typeId === (rlTypeInput ? rlTypeInput.value : ''));
  if (preselected) preselected.classList.add('selected');
  if (rlDays) rlDays.textContent = getDays();

  [rlFrom, rlTo].forEach(el => el && el.addEventListener('change', refreshLeave));

  const rlForm = $('#requestLeaveForm');
  if (rlForm) {
    rlForm.addEventListener('submit', e => {
      let msg = '';
      if (!rlTypeInput.value) msg = 'Please select a leave type.';
      else if (!rlFrom.value || !rlTo.value) msg = 'Please pick both dates.';
      else msg = leaveProblem();

      if (msg) {
        e.preventDefault();
        showLeaveError(msg);
      }
    });
  }

  function computeDays() {
    if (!rlFrom || !rlTo || !rlDays) return;
    const a = rlFrom.value ? new Date(rlFrom.value) : null;
    const b = rlTo.value ? new Date(rlTo.value) : null;
    let d = 0;
    if (a && b) {
      const diff = Math.round((b - a) / 86400000) + 1;
      d = diff > 0 ? diff : 0;
    }
    rlDays.textContent = d || '0';
    if (rlError) rlError.textContent = (a && b && b < a) ? 'End date must be after start date.' : '';
  }
  [rlFrom, rlTo].forEach(el => el && el.addEventListener('change', computeDays));
  computeDays();

  if ($('#requestLeaveForm')) {
    $('#requestLeaveForm').addEventListener('submit', e => {
      if (!rlTypeInput.value) { e.preventDefault(); rlError.textContent = 'Please select a leave type.'; }
      else if (!rlFrom.value || !rlTo.value) { e.preventDefault(); rlError.textContent = 'Please pick both dates.'; }
      else if (new Date(rlTo.value) < new Date(rlFrom.value)) { e.preventDefault(); rlError.textContent = 'End date must be after start date.'; }
    });
  }

  // ----------------------------------------------------------
  //  Auto-open success modal after a redirect
  // ----------------------------------------------------------
    if (CFG.openModal) {
    const map = {
      success_clock_in: 'successClockInModal',
      success_clock_out: 'successClockOutModal',
      success_leave: 'successLeaveModal',
      success_enroll: 'successEnrollModal',
      request_leave: 'requestLeaveModal'
    };
    const id = map[CFG.openModal];
    if (id) openModal(id);
  }

  if (CFG.leaveError) {
    showLeaveError(CFG.leaveError);
  }

  // ----------------------------------------------------------
  //  Recent-leave "View" buttons (Detail Modal)
  // ----------------------------------------------------------
  const typeColors = {
      'Annual':    'var(--blue)',
      'Sick':      'var(--red)',
      'Maternity': 'var(--pink)',
      'Paternity': 'var(--yellow)',
      'Emergency': 'var(--red)',
      'Unpaid':    'var(--darkgreen)'
  };
  
  $$('.leave-view-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      const d = btn.dataset;
      
      $('#lrReqId').textContent = d.id;
      
      const hStatus = $('#lrHeaderStatus');
      hStatus.textContent = d.status;
      hStatus.className = 'status-pill status-' + d.status.toLowerCase();
      
      // Formatting the range nicely
      $('#lrDateRange').innerHTML = d.range.replace(' - ', ' –<br>');
      $('#lrDays').textContent = d.days;
      $('#lrReason').textContent = '“' + (d.reason || 'No reason provided') + '”';
      
      const typeEl = $('#lrType');
      typeEl.textContent = d.type;
      typeEl.style.color = typeColors[d.type] || 'var(--darkblue)';
      
      const statusEl = $('#lrStatusText');
      statusEl.textContent = d.status;
      
      if (d.status.toLowerCase() === 'approved' || d.status.toLowerCase() === 'accepted') {
          statusEl.style.color = 'var(--darkgreen)';
      } else if (d.status.toLowerCase() === 'rejected') {
          statusEl.style.color = 'var(--red)';
      } else if (d.status.toLowerCase() === 'pending') {
          statusEl.style.color = 'var(--yellow)';
      } else {
          statusEl.style.color = 'var(--darkblue)';
      }
      
      $('#lrStatusText').textContent = d.status;
      
      // Only show the "Withdraw" button if it's still Pending!
      const actions = $('#lrDetailActions');
      const notesBlock = $('#lrNotesBlock');
      const notesText = $('#lrNotes');

      if (d.status.toLowerCase() === 'pending') {
          actions.style.display = 'flex';
          $('#lrWithdrawForm').action = '/portal/leave/' + d.dbid + '/withdraw';
          notesBlock.style.display = 'none'; // Hide notes when pending
      } else {
          actions.style.display = 'none'; // Hide withdraw when decided
          notesBlock.style.display = 'block'; // Show notes
          notesText.textContent = d.note ? '“' + d.note + '”' : 'No notes added.';
      }
      
      openModal('leaveDetailModal');
    });
  });

  // ----------------------------------------------------------
  //  Table sorting (both portal tables)
  // ----------------------------------------------------------
  $$('.att-table th, .leave-table th').forEach((header, index) => {
    const icon = header.querySelector('.sort-icon');
    if (!icon) return;
    let asc = true;
    header.style.cursor = 'pointer';
    const colIndex = Array.from(header.parentNode.children).indexOf(header);
    header.addEventListener('click', () => {
      const table = header.closest('table');
      const tbody = table.querySelector('tbody');
      const rows = Array.from(tbody.querySelectorAll('tr')).filter(r => !r.querySelector('[colspan]'));
      rows.sort((a, b) => {
        const x = a.children[colIndex]?.textContent.trim() || '';
        const y = b.children[colIndex]?.textContent.trim() || '';
        const num = !isNaN(parseFloat(x)) && !isNaN(parseFloat(y));
        return num ? (asc ? x - y : y - x)
                   : (asc ? x.localeCompare(y, undefined, { numeric: true }) : y.localeCompare(x, undefined, { numeric: true }));
      });
      rows.forEach(r => tbody.appendChild(r));
      asc = !asc;
      icon.textContent = asc ? '▲' : '▼';
    });
  });
})();
