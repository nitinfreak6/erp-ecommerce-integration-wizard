/*
 * One question per screen.
 *
 * A form marked data-flow holds several [data-slide] sections. Only one is shown at a time; Next checks
 * the visible question, Back goes to the previous one, and the last Next submits the form. Without
 * JavaScript every question is shown on one page and the form submits normally.
 */

function initFlow(form) {
    const slides = [...form.querySelectorAll('[data-slide]')];
    if (slides.length === 0) return;

    const nextBtn = form.querySelector('[data-next]');
    const backBtn = form.querySelector('[data-back]');
    const backLink = form.querySelector('[data-back-link]');
    const submitBtn = form.querySelector('[data-submit]');
    const hint = form.querySelector('[data-hint]');
    const nextLabel = nextBtn?.querySelector('[data-label]');
    const arrow = nextBtn?.querySelector('[data-arrow]');
    const progress = document.querySelector('[data-progress]');
    const fill = progress?.querySelector('.sw-progress-bar');
    const from = Number(progress?.dataset.from ?? 0);
    const to = Number(progress?.dataset.to ?? 0);
    const finalLabel = form.dataset.submitLabel || 'Continue';
    const busyLabel = form.dataset.busyLabel || 'One moment…';
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // Start on the first question that has a server-side error, otherwise the first one.
    let index = Math.max(0, slides.findIndex((s) => s.hasAttribute('data-has-error')));
    let busy = false;

    const usable = (i) => i >= 0 && i < slides.length && !slides[i].hasAttribute('data-skip');
    const step = (at, dir) => {
        let i = at + dir;
        while (i >= 0 && i < slides.length && !usable(i)) i += dir;
        return i >= 0 && i < slides.length ? i : -1;
    };

    function setProgress(fraction) {
        if (!fill || to <= from) return;
        fill.style.width = `${from + (to - from) * Math.min(1, Math.max(0, fraction))}%`;
    }

    function slideFraction(i) {
        const visible = slides.filter((_, n) => usable(n));
        return visible.indexOf(slides[i]) / Math.max(1, visible.length);
    }

    function focusFirst(slide) {
        const target = slide.querySelector('[data-autofocus]')
            || slide.querySelector('input:not([type=radio]):not([type=checkbox]):not([type=range]):not([type=hidden]):not(:disabled), select:not(:disabled), textarea:not(:disabled)');
        target?.focus({ preventScroll: true });
    }

    function show(i, dir) {
        index = i;
        slides.forEach((s, n) => {
            s.hidden = n !== i;
            s.classList.remove('sw-in-next', 'sw-in-back');
        });
        const slide = slides[i];
        if (!reduceMotion && dir !== 'init') slide.classList.add(dir === 'back' ? 'sw-in-back' : 'sw-in-next');

        const hasPrev = step(i, -1) !== -1;
        const isLast = step(i, 1) === -1;
        if (backBtn) backBtn.hidden = !hasPrev;
        if (backLink) backLink.hidden = hasPrev;
        if (nextLabel) nextLabel.textContent = isLast ? finalLabel : 'Next';
        if (arrow) arrow.hidden = false;
        if (hint) hint.hidden = !slide.querySelector('input:not([type=radio]):not([type=checkbox]):not([type=range]), select');
        setProgress(slideFraction(i));
        slide.dispatchEvent(new CustomEvent('flow:enter', { bubbles: true, detail: { index: i, direction: dir } }));
        if (dir !== 'init' || window.matchMedia('(hover: hover)').matches) focusFirst(slide);

        // After scrolling down one question, the next would start above the screen, behind the header that stays
        // at the top. Bring its heading back into view (the page's scroll padding leaves room for the header).
        const under = document.querySelector('[data-site-header]')?.getBoundingClientRect().bottom ?? 0;
        // Measured on the form, which holds still: the new question is still sliding into place.
        if (dir !== 'init' && form.getBoundingClientRect().top < under) {
            form.scrollIntoView({ block: 'start', behavior: 'auto' });
        }
    }

    function setError(slide, message, el) {
        const box = slide.querySelector('[data-error]');
        if (box) {
            box.textContent = message;
            box.hidden = false;
        }
        if (el) el.setAttribute('aria-invalid', 'true');
        if (!reduceMotion) {
            slide.classList.remove('sw-shake');
            void slide.offsetWidth;   // restart the animation
            slide.classList.add('sw-shake');
        }
        el?.focus({ preventScroll: true });
        return false;
    }

    function clearError(slide) {
        const box = slide.querySelector('[data-error]');
        if (box) box.hidden = true;
        slide.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
    }

    function validate(slide) {
        clearError(slide);

        for (const group of slide.querySelectorAll('[data-choice-group][data-required]')) {
            if (!group.querySelector('input:checked')) {
                return setError(slide, group.dataset.message || 'Please choose an option to continue.');
            }
        }
        for (const el of slide.querySelectorAll('input:not([type=radio]):not([type=checkbox]):not([type=hidden]), select, textarea')) {
            if (el.disabled) continue;
            if (!el.checkValidity()) return setError(slide, el.dataset.message || el.validationMessage, el);
        }

        return true;
    }

    function submit() {
        if (busy) return;
        busy = true;
        setProgress(1);
        if (nextBtn) {
            nextBtn.disabled = true;
            if (nextLabel) nextLabel.textContent = busyLabel;
            if (arrow) arrow.hidden = true;
            nextBtn.querySelector('[data-spinner]')?.removeAttribute('hidden');
        }
        try {
            form.requestSubmit(submitBtn || undefined);
        } catch {
            form.submit();
        }
    }

    function next() {
        if (busy || !validate(slides[index])) return;
        const n = step(index, 1);
        n === -1 ? submit() : show(n, 'next');
    }

    function back() {
        if (busy) return;
        const p = step(index, -1);
        if (p !== -1) show(p, 'back');
    }

    form.classList.add('is-ready');
    if (submitBtn) submitBtn.hidden = true;
    nextBtn?.addEventListener('click', next);
    backBtn?.addEventListener('click', back);

    form.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' || e.isComposing || e.shiftKey) return;
        const t = e.target;
        if (t.matches('textarea, button, a, summary')) return;
        e.preventDefault();
        next();
    });

    form.addEventListener('input', (e) => {
        clearError(slides[index]);

        // A number box and its slider move together.
        const syncTo = e.target.dataset?.sync && document.querySelector(e.target.dataset.sync);
        if (syncTo) syncTo.value = e.target.value;
    });

    form.addEventListener('change', (e) => {
        clearError(slides[index]);
        const slide = e.target.closest('[data-slide]');
        if (slide?.hasAttribute('data-autoadvance') && e.target.matches('input[type=radio]')) {
            window.setTimeout(next, reduceMotion ? 0 : 260);
        }
    });

    // Quick-pick chips fill the number box next to them.
    form.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-fill]');
        if (!chip) return;
        const input = form.querySelector(chip.dataset.fill);
        if (input) {
            input.value = chip.dataset.value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.focus({ preventScroll: true });
        }
    });

    show(index, 'init');
}

document.querySelectorAll('[data-flow]').forEach(initFlow);

/*
 * A form marked data-plain-form shows all its questions on one screen. It checks everything when the
 * visitor presses Continue, shows the first problem, and fills number boxes from the quick-pick chips.
 * "Save and finish later" skips the checks (it has no required answers beyond who you are).
 */
function initPlainForm(form) {
    const box = form.querySelector('[data-error]');

    const fail = (message, el) => {
        if (box) {
            box.textContent = message;
            box.hidden = false;
        }
        el?.setAttribute('aria-invalid', 'true');
        (el ?? box)?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        el?.focus({ preventScroll: true });
    };

    const clear = () => {
        if (box) box.hidden = true;
        form.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
        form.querySelectorAll('[data-error-for]').forEach((el) => { el.hidden = true; });
    };

    // A field may have its own place for a message, right beside it.
    const slotFor = (el) => el.id && form.querySelector(`[data-error-for="${el.id}"]`);

    // While a slow request runs (testing a connection), say so and do not send it twice.
    const button = form.dataset.busyLabel ? form.querySelector('button[type=submit]') : null;
    const label = button?.querySelector('[data-label]');
    const usualLabel = label?.textContent;
    const setBusy = (busy) => {
        if (!button) return;
        button.disabled = busy;
        if (label) label.textContent = busy ? form.dataset.busyLabel : usualLabel;
        button.querySelector('[data-spinner]')?.toggleAttribute('hidden', !busy);
        button.querySelector('[data-arrow]')?.toggleAttribute('hidden', busy);
    };
    window.addEventListener('pageshow', () => setBusy(false));   // coming back with the browser's Back button

    form.addEventListener('submit', (e) => {
        if (e.submitter?.value === 'save_later') return;
        clear();

        const invalid = [...form.querySelectorAll('input:not([type=radio]):not([type=checkbox]):not([type=hidden]), select, textarea')]
            .filter((el) => !el.disabled && !el.checkValidity());
        if (invalid.length) {
            e.preventDefault();
            if (!slotFor(invalid[0])) return fail(invalid[0].dataset.message || invalid[0].validationMessage, invalid[0]);

            // Every missing field is marked at once, so they can all be fixed in one go.
            for (const el of invalid) {
                const slot = slotFor(el);
                el.setAttribute('aria-invalid', 'true');
                if (slot) {
                    slot.textContent = el.dataset.message || el.validationMessage;
                    slot.hidden = false;
                }
            }
            invalid[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
            invalid[0].focus({ preventScroll: true });
            return;
        }
        for (const group of form.querySelectorAll('[data-choice-group][data-required]')) {
            if (!group.querySelector('input:checked')) {
                e.preventDefault();
                return fail(group.dataset.message || 'Please choose an option to continue.', null) || group.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
        }
        setBusy(true);
    });

    // On a computer, put the cursor in the first box (on a phone that would throw up the keyboard).
    if (form.hasAttribute('data-focus-first') && window.matchMedia('(hover: hover)').matches) {
        form.querySelector('input:not([type=hidden])')?.focus({ preventScroll: true });
    }

    // Fixing one box leaves the messages beside the others in place.
    const fixing = (e) => {
        const slot = slotFor(e.target);
        if (!slot) return clear();
        slot.hidden = true;
        e.target.removeAttribute('aria-invalid');
    };
    form.addEventListener('input', fixing);
    form.addEventListener('change', fixing);

    form.addEventListener('click', (e) => {
        const chip = e.target.closest('[data-fill]');
        const input = chip && form.querySelector(chip.dataset.fill);
        if (input) {
            input.value = chip.dataset.value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
}

document.querySelectorAll('[data-plain-form]').forEach(initPlainForm);
