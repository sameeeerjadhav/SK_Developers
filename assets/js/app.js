(function () {
  var menuBtn = document.getElementById('menuBtn');
  var sidebar = document.getElementById('sidebar');
  var overlay = document.getElementById('sidebarOverlay');

  function closeSidebar() {
    if (!sidebar) return;
    sidebar.classList.remove('open');
    if (overlay) overlay.classList.remove('show');
    document.body.classList.remove('sidebar-open');
  }

  function openSidebar() {
    if (!sidebar) return;
    sidebar.classList.add('open');
    if (overlay) overlay.classList.add('show');
    document.body.classList.add('sidebar-open');
  }

  if (menuBtn) {
    menuBtn.addEventListener('click', function () {
      if (sidebar && sidebar.classList.contains('open')) closeSidebar();
      else openSidebar();
    });
  }
  if (overlay) overlay.addEventListener('click', closeSidebar);

  // Close drawer after tapping a nav link on mobile
  if (sidebar) {
    sidebar.querySelectorAll('a.nav-link').forEach(function (link) {
      link.addEventListener('click', function () {
        if (window.matchMedia('(max-width: 900px)').matches) closeSidebar();
      });
    });
  }

  // Keep sidebar scroll position across full-page navigations
  (function () {
    var nav = document.getElementById('sidebarNav') || (sidebar && sidebar.querySelector('.nav'));
    if (!nav) return;
    var key = 'sk_dev_sidebar_scroll';

    function persist() {
      try { sessionStorage.setItem(key, String(nav.scrollTop)); } catch (e) {}
    }

    function restore() {
      try {
        var saved = sessionStorage.getItem(key);
        if (saved === null) return;
        var top = parseInt(saved, 10) || 0;
        nav.scrollTop = top;
        // Re-apply after layout settles (fonts / active styles)
        requestAnimationFrame(function () { nav.scrollTop = top; });
      } catch (e) {}
    }

    restore();
    nav.addEventListener('scroll', persist, { passive: true });
    nav.querySelectorAll('a.nav-link').forEach(function (link) {
      link.addEventListener('click', persist);
    });
    window.addEventListener('pagehide', persist);
  })();

  window.addEventListener('resize', function () {
    if (window.matchMedia('(min-width: 901px)').matches) closeSidebar();
  });

  // User account dropdown
  var userMenu = document.getElementById('userMenu');
  var userMenuBtn = document.getElementById('userMenuBtn');
  var userDropdown = document.getElementById('userDropdown');

  function closeUserMenu() {
    if (!userMenu || !userMenuBtn || !userDropdown) return;
    userMenu.classList.remove('open');
    userMenuBtn.setAttribute('aria-expanded', 'false');
    userDropdown.hidden = true;
  }

  function openUserMenu() {
    if (!userMenu || !userMenuBtn || !userDropdown) return;
    userMenu.classList.add('open');
    userMenuBtn.setAttribute('aria-expanded', 'true');
    userDropdown.hidden = false;
  }

  if (userMenuBtn && userDropdown) {
    userMenuBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      if (userMenu.classList.contains('open')) closeUserMenu();
      else openUserMenu();
    });
    document.addEventListener('click', function (e) {
      if (!userMenu.contains(e.target)) closeUserMenu();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeUserMenu();
    });
  }

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function fillSelect(target, rows, emptyLabel) {
    var html = '<option value="">' + escapeHtml(emptyLabel || 'None') + '</option>';
    (rows || []).forEach(function (row) {
      var label = row.label || row.name || '';
      html += '<option value="' + escapeHtml(row.id) + '">' + escapeHtml(label) + '</option>';
    });
    target.innerHTML = html;
    // Let page scripts (e.g. project particulars on Transactions) react to the new options.
    try { target.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
  }

  function loadJson(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('Request failed');
      return r.json();
    });
  }

  document.querySelectorAll('[data-company-projects]').forEach(function (select) {
    select.addEventListener('change', function () {
      var targetId = select.getAttribute('data-company-projects');
      var target = document.getElementById(targetId);
      if (!target) return;
      var companyId = select.value;
      var url = select.getAttribute('data-projects-url') || '../api/projects.php';
      loadJson(url + '?company_id=' + encodeURIComponent(companyId))
        .then(function (rows) {
          fillSelect(target, rows.map(function (r) {
            return { id: r.id, label: r.name };
          }), 'All / none');
        })
        .catch(function () {
          fillSelect(target, [], 'All / none');
        });
    });
  });

  document.querySelectorAll('[data-company-accounts]').forEach(function (select) {
    select.addEventListener('change', function () {
      var targetIds = (select.getAttribute('data-company-accounts') || '').split(',');
      var companyId = select.value;
      var url = select.getAttribute('data-accounts-url') || '../api/bank-accounts.php';
      var emptyLabel = select.getAttribute('data-accounts-empty-label') || 'None';
      loadJson(url + '?company_id=' + encodeURIComponent(companyId))
        .then(function (rows) {
          var options = rows.map(function (r) {
            return { id: r.id, label: (r.account_name || '') + ' — ' + (r.bank_name || '') };
          });
          targetIds.forEach(function (tid) {
            var t = document.getElementById(tid.trim());
            if (t) fillSelect(t, options, emptyLabel);
          });
        })
        .catch(function () {
          targetIds.forEach(function (tid) {
            var t = document.getElementById(tid.trim());
            if (t) fillSelect(t, [], emptyLabel);
          });
        });
    });
  });

  document.querySelectorAll('[data-company-partners]').forEach(function (select) {
    select.addEventListener('change', function () {
      var targetId = select.getAttribute('data-company-partners');
      var target = document.getElementById(targetId);
      if (!target) return;
      var companyId = select.value;
      var url = select.getAttribute('data-partners-url') || '../api/partners.php';
      loadJson(url + '?company_id=' + encodeURIComponent(companyId))
        .then(function (rows) {
          fillSelect(target, rows.map(function (r) {
            return { id: r.id, label: r.name };
          }), 'None');
        })
        .catch(function () {
          fillSelect(target, [], 'None');
        });
    });
  });

  // Expandable table rows: click a row to reveal its detail row underneath
  document.querySelectorAll('[data-row-toggle]').forEach(function (row) {
    row.addEventListener('click', function (e) {
      if (e.target.closest('a, button, input, select, textarea, label')) return;
      var detail = document.getElementById(row.getAttribute('data-row-toggle'));
      if (!detail) return;
      detail.hidden = !detail.hidden;
      row.classList.toggle('row-expanded', !detail.hidden);
    });
  });

  // Booking payment forms (record payment, and the initial payment on booking creation):
  // Cash vs Bank transfer toggles the account picker
  document.addEventListener('change', function (e) {
    if (!e.target.classList.contains('pay-mode-radio')) return;
    var form = e.target.closest('form');
    if (!form) return;
    var group = form.querySelector('.pay-bank-account-group');
    var select = form.querySelector('.pay-bank-account-select');
    if (!group || !select) return;
    var isBank = e.target.value === 'bank';
    group.style.display = isBank ? '' : 'none';
    if (!isBank) select.value = '';
  });

  // Live "remaining after this entry" preview on booking payment forms
  document.addEventListener('input', function (e) {
    if (!e.target.classList.contains('pay-amount-field')) return;
    var form = e.target.closest('form.record-payment-form');
    if (!form) return;
    var base = parseFloat(form.getAttribute('data-remaining')) || 0;
    var received = parseFloat(form.querySelector('[name="amount_received"]').value) || 0;
    var returned = parseFloat(form.querySelector('[name="amount_returned"]').value) || 0;
    var next = base - received + returned;
    var preview = form.querySelector('.remaining-preview');
    if (!preview) return;
    preview.textContent = '₹' + next.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    preview.classList.toggle('text-danger', next > 0);
    preview.classList.toggle('text-success', next <= 0);
  });

  // Live "principal portion" preview on loan repayment forms (record + inline edit)
  document.addEventListener('input', function (e) {
    if (!e.target.classList.contains('repay-calc-field')) return;
    var form = e.target.closest('form.repay-edit-form');
    if (!form) return;
    var amount = parseFloat(form.querySelector('[name="amount"]').value) || 0;
    var interest = parseFloat(form.querySelector('[name="interest_amount"]').value) || 0;
    if (interest > amount) interest = amount;
    var principal = Math.max(0, amount - interest);
    var preview = form.querySelector('.repay-principal-preview');
    if (!preview) return;
    preview.value = '₹' + principal.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  });

  // Bulk-select export toolbars (Investments, Loan Repayments, Bookings, etc.)
  // Checkboxes may live outside the <form> DOM subtree (associated via form="…"
  // so they can sit inside per-row edit forms without illegally nesting forms).
  document.querySelectorAll('form.bulk-export-form').forEach(function (exportForm) {
    var selectAll = exportForm.querySelector('.select-all-toggle');
    var selectedCount = exportForm.querySelector('.selected-count');
    var exportBtns = exportForm.querySelectorAll('[name="export_action"]');

    var getCheckboxes = function () {
      return Array.prototype.filter.call(document.querySelectorAll('.bulk-checkbox'), function (el) {
        return el.form === exportForm;
      });
    };

    var scopeInput = exportForm.querySelector('input[name="export_scope"]');

    var refreshToolbar = function () {
      var boxes = getCheckboxes();
      var checked = boxes.filter(function (b) { return b.checked; });
      if (selectedCount) selectedCount.textContent = checked.length + ' selected';
      exportBtns.forEach(function (btn) { btn.disabled = false; });
      if (selectAll) {
        selectAll.checked = boxes.length > 0 && checked.length === boxes.length;
        selectAll.indeterminate = checked.length > 0 && checked.length < boxes.length;
      }
      if (scopeInput) {
        scopeInput.value = (selectAll && selectAll.checked && boxes.length > 0) ? 'all' : 'selected';
      }
    };

    document.addEventListener('change', function (e) {
      if (e.target.classList.contains('bulk-checkbox') && e.target.form === exportForm) refreshToolbar();
    });

    if (selectAll) {
      selectAll.addEventListener('change', function () {
        getCheckboxes().forEach(function (b) { b.checked = selectAll.checked; });
        refreshToolbar();
      });
    }

    refreshToolbar();
  });

  // Repeatable field rows (e.g. multiple borrowers on a bank loan)
  document.querySelectorAll('[data-repeat-add]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var container = document.querySelector('[data-repeat-container="' + btn.getAttribute('data-repeat-add') + '"]');
      var template = document.getElementById(btn.getAttribute('data-repeat-template'));
      if (!container || !template) return;
      container.appendChild(template.content.cloneNode(true));
    });
  });

  document.addEventListener('click', function (e) {
    var removeBtn = e.target.closest('[data-repeat-remove]');
    if (!removeBtn) return;
    var row = removeBtn.closest('.repeat-row');
    var container = row && row.parentElement;
    if (!row || !container) return;
    if (container.children.length > 1) {
      row.remove();
    } else {
      row.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
    }
  });

  document.querySelectorAll('[data-confirm]').forEach(function (el) {
    el.addEventListener('click', function (e) {
      if (!confirm(el.getAttribute('data-confirm') || 'Are you sure?')) {
        e.preventDefault();
      }
    });
  });
})();
