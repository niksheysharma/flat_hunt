// FlatMate Finder — vanilla JS: client-side sort/filter, form validation, confirms.
(() => {
    'use strict';

    /* ---------- 1. Client-side sort + quick filter on index.php ---------- */
    const grid = document.getElementById('roomGrid');
    if (grid) {
        const cards       = Array.from(grid.querySelectorAll('.room-card'));
        const search      = document.getElementById('quickSearch');
        const sortBy      = document.getElementById('sortBy');
        const privateOnly = document.getElementById('privateOnly');
        const noMatch     = document.getElementById('noClientMatch');
        const roomCount   = document.getElementById('roomCount');
        const totalRooms  = Number(roomCount?.dataset.total || cards.length);

        const sorters = {
            'newest':     (a, b) => Number(b.dataset.created) - Number(a.dataset.created),
            'rent-asc':   (a, b) => Number(a.dataset.rent) - Number(b.dataset.rent),
            'rent-desc':  (a, b) => Number(b.dataset.rent) - Number(a.dataset.rent),
            'slots-desc': (a, b) => Number(b.dataset.slots) - Number(a.dataset.slots),
        };

        const apply = () => {
            const q = (search?.value || '').trim().toLowerCase();
            let visible = 0;

            cards.sort(sorters[sortBy?.value] || sorters.newest).forEach(card => {
                const show = (!q || (card.dataset.text || '').includes(q))
                          && (!privateOnly?.checked || card.dataset.type === 'Private');
                card.classList.toggle('hidden', !show);
                if (show) visible++;
                grid.appendChild(card); // re-append in sorted order
            });
            noMatch?.classList.toggle('hidden', visible > 0);
            if (roomCount) {
                roomCount.textContent = (q || privateOnly?.checked)
                    ? `Showing ${visible} of ${totalRooms} open room${totalRooms === 1 ? '' : 's'}`
                    : `${totalRooms} open room${totalRooms === 1 ? '' : 's'} available`;
            }
        };

        search?.addEventListener('input', apply);
        sortBy?.addEventListener('change', apply);
        privateOnly?.addEventListener('change', apply);

        document.getElementById('clearQuickSearch')?.addEventListener('click', () => {
            if (search) search.value = '';
            if (privateOnly) privateOnly.checked = false;
            apply();
        });
    }

    const filterForm = document.getElementById('filterForm');
    if (filterForm) {
        const maxRentInput = document.getElementById('maxRentInput');
        document.querySelectorAll('.preset-btn[data-budget]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (maxRentInput) maxRentInput.value = btn.dataset.budget || '';
                filterForm.requestSubmit ? filterForm.requestSubmit() : filterForm.submit();
            });
        });

        filterForm.addEventListener('submit', () => {
            const btn = document.getElementById('applyFiltersBtn');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Applying…';
            }
        });
    }

    /* ---------- 1b. Student message counter, template & password toggle ---------- */
    document.querySelectorAll('textarea[data-counter]').forEach(area => {
        const max = Number(area.getAttribute('maxlength')) || 500;
        const counter = document.createElement('span');
        counter.className = 'char-counter';
        const update = () => { counter.textContent = `${area.value.length} / ${max}`; };
        area.insertAdjacentElement('afterend', counter);
        area.addEventListener('input', update);
        update();
    });

    const introBtn = document.getElementById('useStudentIntro');
    const reqMsg   = document.getElementById('requestMessage');
    if (introBtn && reqMsg) {
        introBtn.addEventListener('click', () => {
            reqMsg.value = "Hi! I'm a college student looking for a clean, quiet room near campus. I'm tidy, respectful of house rules, and would love to schedule a quick visit.";
            reqMsg.dispatchEvent(new Event('input'));
            reqMsg.focus();
        });
    }

    document.querySelectorAll('input[type="password"]').forEach(pw => {
        const wrap = document.createElement('div');
        wrap.className = 'pw-wrap';
        pw.parentNode.insertBefore(wrap, pw);
        wrap.appendChild(pw);

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'pw-toggle';
        toggle.textContent = 'Show';
        toggle.addEventListener('click', () => {
            const show = pw.type === 'password';
            pw.type = show ? 'text' : 'password';
            toggle.textContent = show ? 'Hide' : 'Show';
        });
        wrap.appendChild(toggle);
    });

    /* ---------- 2. Form validation (forms with data-validate) ---------- */
    const today = new Date().toISOString().slice(0, 10);

    const setError = (field, msg) => {
        field.classList.add('invalid');
        let err = field.parentElement.querySelector('.field-error');
        if (!err) {
            err = document.createElement('span');
            err.className = 'field-error';
            field.insertAdjacentElement('afterend', err);
        }
        err.textContent = msg;
    };

    const clearError = field => {
        field.classList.remove('invalid');
        field.parentElement.querySelector('.field-error')?.remove();
    };

    const validateField = field => {
        clearError(field);
        const v = field.value.trim();

        if (field.required && !v) {
            return setError(field, 'This field is required.'), false;
        }
        if (!v) return true;

        if (field.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) {
            return setError(field, 'Enter a valid email.'), false;
        }
        if (field.minLength > 0 && v.length < field.minLength) {
            return setError(field, `At least ${field.minLength} characters.`), false;
        }
        if (field.type === 'number') {
            const n = Number(v);
            if (Number.isNaN(n)) return setError(field, 'Enter a valid number.'), false;
            if (field.min !== '' && n < Number(field.min)) {
                return setError(field, `Must be ≥ ${field.min}.`), false;
            }
            if (field.max !== '' && n > Number(field.max)) {
                return setError(field, `Must be ≤ ${field.max}.`), false;
            }
        }
        if (field.dataset.future !== undefined && v < today) {
            return setError(field, 'Date cannot be in the past.'), false;
        }
        return true;
    };

    document.querySelectorAll('form[data-validate]').forEach(form => {
        const minInput = form.querySelector('[data-budget-min]');
        const maxInput = form.querySelector('[data-budget-max]');

        form.querySelectorAll('input, select, textarea').forEach(field => {
            field.addEventListener('input', () => validateField(field));
            field.addEventListener('change', () => validateField(field));
        });

        form.addEventListener('submit', e => {
            let ok = true;
            form.querySelectorAll('input, select, textarea').forEach(field => {
                if (!validateField(field)) ok = false;
            });

            if (minInput && maxInput && minInput.value !== '' && maxInput.value !== '') {
                const minVal = Number(minInput.value);
                const maxVal = Number(maxInput.value);
                if (maxVal < minVal) {
                    setError(maxInput, 'Max budget must be ≥ min budget.');
                    ok = false;
                }
            }

            if (!ok) e.preventDefault();
        });
    });

    /* ---------- 3. Confirm prompts (forms/buttons with data-confirm) ---------- */
    document.querySelectorAll('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', e => {
            const msg = form.dataset.confirm || 'Are you sure?';
            if (!window.confirm(msg)) e.preventDefault();
        });
    });

    /* ---------- 4. Splitwise exact-split live validation (expenses.php) ---------- */
    const splitTypeSelect = document.getElementById('splitTypeSelect');
    const exactSplitsBox  = document.getElementById('exactSplitsBox');
    const expTotalAmount  = document.getElementById('expTotalAmount');
    const exactStatus     = document.getElementById('exactSplitStatus');
    const expenseForm     = document.getElementById('expenseForm');

    if (splitTypeSelect && exactSplitsBox) {
        const exactInputs = Array.from(exactSplitsBox.querySelectorAll('.exact-input'));

        const updateExactStatus = () => {
            const total = Number(expTotalAmount?.value || 0);
            const sum   = exactInputs.reduce((acc, inp) => acc + (Number(inp.value) || 0), 0);
            const diff  = total - sum;
            if (exactStatus) {
                if (Math.abs(diff) <= 0.01 && total > 0) {
                    exactStatus.textContent = `Sum: ₹${sum.toFixed(2)} / ₹${total.toFixed(2)} ✓ Matches`;
                    exactStatus.style.color = '#6ee7b7';
                } else {
                    exactStatus.textContent = `Sum: ₹${sum.toFixed(2)} / ₹${total.toFixed(2)} (Remaining: ₹${diff.toFixed(2)})`;
                    exactStatus.style.color = '#fca5a5';
                }
            }
            return Math.abs(diff) <= 0.01;
        };

        const toggleExactBox = () => {
            const isExact = splitTypeSelect.value === 'EXACT';
            exactSplitsBox.classList.toggle('hidden', !isExact);
            if (isExact) updateExactStatus();
        };

        splitTypeSelect.addEventListener('change', toggleExactBox);
        expTotalAmount?.addEventListener('input', updateExactStatus);
        exactInputs.forEach(inp => inp.addEventListener('input', updateExactStatus));
        toggleExactBox();

        expenseForm?.addEventListener('submit', e => {
            if (splitTypeSelect.value === 'EXACT' && !updateExactStatus()) {
                e.preventDefault();
                exactStatus?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });
    }

    /* ---------- 5. Estimated Monthly Cost Split (room.php) ---------- */
    const costEstimator = document.getElementById('costEstimator');
    if (costEstimator) {
        const extraInput = document.getElementById('extraCostInput');
        const totalOut   = document.getElementById('estimatedMonthlyTotal');
        const baseRent   = Number(costEstimator.dataset.rent || 0);
        const avgBills   = Number(costEstimator.dataset.bills || 0);

        const updateCost = () => {
            const extra = Math.max(0, Number(extraInput?.value || 0));
            if (totalOut) {
                totalOut.textContent = '₹' + Math.round(baseRent + avgBills + extra).toLocaleString('en-IN');
            }
        };
        extraInput?.addEventListener('input', updateCost);
    }

    /* ---------- 6. Optional Chat Drawer toggle (room.php) ---------- */
    const chatPanel  = document.getElementById('chatPanel');
    const chatFab    = document.getElementById('chatFab');
    const closeChat  = document.getElementById('closeChatDrawer');
    const chatThread = document.querySelector('.chat-thread');

    if (chatPanel) {
        const openChat = () => {
            chatPanel.classList.remove('hidden');
            chatFab?.classList.add('hidden');
            if (chatThread) chatThread.scrollTop = chatThread.scrollHeight;
        };
        const hideChat = () => {
            chatPanel.classList.add('hidden');
            chatFab?.classList.remove('hidden');
        };

        document.querySelectorAll('[data-open-chat]').forEach(btn => {
            btn.addEventListener('click', openChat);
        });
        closeChat?.addEventListener('click', hideChat);

        if (window.location.hash === '#chatPanel') {
            openChat();
        }
    }
})();