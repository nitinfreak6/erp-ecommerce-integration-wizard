/*
 * The category dropdowns (the "Match your categories" screen).
 *
 * Each one looks like an ordinary dropdown. Opening it shows a search box and the target's main
 * categories; typing searches all of them. A choice is one line: the category's own name, then the
 * category it sits in. Only one dropdown is open at a time. Names from the server are written as text,
 * never as HTML.
 */

const parts = (name) => name.split(' > ');

/** "in Clothing Tops"; two choices with the same name and parent also show what is above the parent. */
function placeOf(category, all) {
    const own = parts(category.name);
    if (own.length < 2) return '';
    const short = own.slice(-2).join(' > ');
    const twin = all.some((other) => other.id !== category.id && parts(other.name).slice(-2).join(' > ') === short);
    return `in ${twin ? own.slice(-3, -1).join(' › ') : own[own.length - 2]}`;
}

let openPicker = null;
let mainCategories = null; // asked for once, whichever dropdown is opened first

function initPicker(picker, searchUrl) {
    const box = picker.querySelector('[data-category-box]');
    const label = picker.querySelector('[data-category-text]');
    const panel = picker.querySelector('[data-category-panel]');
    const input = picker.querySelector('[data-category-search]');
    const list = picker.querySelector('[data-category-list]');
    const status = picker.querySelector('[data-category-status]');
    const hidden = picker.querySelector('[data-category-id]');

    let choices = [];
    let listFor = null; // the words the list on screen answers
    let active = -1;
    let timer = null;
    let asked = 0;

    const say = (text) => { status.textContent = text; };

    function showChosen(name) {
        label.textContent = name === '' ? picker.dataset.empty : parts(name).pop();
        label.classList.toggle('text-slate-400', name === '');
        box.title = name;
    }

    function close(focusBox = false) {
        clearTimeout(timer);
        asked += 1;
        panel.hidden = true;
        box.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
        if (openPicker === close) openPicker = null;
        if (focusBox) box.focus();
    }

    function highlight(index) {
        const options = [...list.children];
        if (options.length === 0) return;
        active = (index + options.length) % options.length;
        options.forEach((option, n) => {
            option.setAttribute('aria-selected', n === active ? 'true' : 'false');
            option.classList.toggle('bg-indigo-50', n === active);
        });
        input.setAttribute('aria-activedescendant', options[active].id);
        options[active].scrollIntoView({ block: 'nearest' });
    }

    function choose(category) {
        hidden.value = category.id;
        showChosen(category.name);
        box.removeAttribute('aria-invalid');
        close(true);
    }

    function show(found, withNone) {
        choices = withNone ? [{ id: '', name: '' }, ...found] : found;
        listFor = null;
        list.replaceChildren(...choices.map((category, n) => {
            const option = document.createElement('li');
            option.id = `${list.id}-${n}`;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.className = 'flex cursor-pointer items-baseline gap-1.5 px-3 py-2 text-sm hover:bg-indigo-50';

            const own = document.createElement('span');
            own.className = category.id === '' ? 'text-slate-500' : 'max-w-[70%] shrink-0 truncate text-slate-900';
            own.textContent = category.id === '' ? picker.dataset.none : parts(category.name).pop();
            option.append(own);

            const place = category.id === '' ? '' : placeOf(category, found);
            if (place !== '') {
                const where = document.createElement('span');
                where.className = 'min-w-0 truncate text-xs text-slate-500';
                where.textContent = place;
                option.append(where);
            }
            option.title = category.name; // the whole path, for anyone who wants it
            // Before the search box loses focus.
            option.addEventListener('mousedown', (e) => { e.preventDefault(); choose(category); });
            return option;
        }));
        list.scrollTop = 0;
        active = -1;
    }

    async function ask(words) {
        const response = await fetch(`${searchUrl}?q=${encodeURIComponent(words)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(response.status === 429 ? 'Too many searches. Wait a minute and try again.' : (body.message || 'The list did not load. Please try again.'));
        }
        return body.categories || [];
    }

    async function load(words) {
        const mine = ++asked;
        say(words === '' ? 'Loading…' : 'Searching…');
        try {
            if (words === '' && !mainCategories) mainCategories = ask('').catch((e) => { mainCategories = null; throw e; });
            const found = await (words === '' ? mainCategories : ask(words));
            if (mine !== asked) return; // an older answer arriving late
            show(found, words === '');
            listFor = words;
            if (words === '') say('Main categories. Type to search all of them.');
            else say(found.length === 0 ? 'No category matches those words. Try another word.' : `${found.length} found.`);
            panel.scrollIntoView({ block: 'nearest' }); // now that the list has its full height
        } catch (e) {
            if (mine !== asked) return;
            show([], words === '');
            say(e instanceof TypeError ? 'The list did not load. Check your connection and try again.' : e.message);
        }
    }

    function open() {
        if (openPicker) openPicker();
        openPicker = close;
        panel.hidden = false;
        box.setAttribute('aria-expanded', 'true');
        input.value = '';
        list.replaceChildren();
        choices = [];
        load('');
        input.focus({ preventScroll: true });
        panel.scrollIntoView({ block: 'nearest' });
    }

    box.addEventListener('click', () => (panel.hidden ? open() : close()));
    box.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (panel.hidden) open();
        }
    });

    input.addEventListener('input', () => {
        clearTimeout(timer);
        asked += 1;
        const words = input.value.trim();
        if (words.length === 1) {
            show([], false);
            say('Type at least 2 letters.');
            return;
        }
        timer = setTimeout(() => load(words), words === '' ? 0 : 350);
    });

    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            // Enter picks from the list; it never sends the form from here.
            e.preventDefault();
            // The highlighted one; with none, the first result for exactly what is typed. Never an old list.
            const words = input.value.trim();
            if (active >= 0) choose(choices[active]);
            else if (words !== '' && listFor === words && choices.length) choose(choices[0]);
        } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            highlight(active + (e.key === 'ArrowDown' ? 1 : -1));
        } else if (e.key === 'Escape') {
            e.preventDefault();
            close(true);
        }
    });

    // Leaving the dropdown, by Tab or by clicking elsewhere, closes it.
    picker.addEventListener('focusout', (e) => {
        if (!panel.hidden && e.relatedTarget && !picker.contains(e.relatedTarget)) close();
    });
    document.addEventListener('mousedown', (e) => {
        if (!panel.hidden && !picker.contains(e.target)) close();
    });
}

document.querySelectorAll('[data-category-form]').forEach((form) => {
    form.querySelectorAll('[data-category-picker]').forEach((picker) => initPicker(picker, form.dataset.searchUrl));
});
