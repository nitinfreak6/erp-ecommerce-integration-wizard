/*
 * The company header and footer: the header gets slimmer once the page is scrolled, the Services menu opens by
 * click or keyboard as well as by pointing at it, the phone menu closes when it should, and a button leads back
 * to the top from the footer.
 */

document.documentElement.classList.add('site-js');

const header = document.querySelector('[data-site-header]');
if (header) {
    // Two limits, further apart than the height the header loses, so it cannot flicker between its sizes.
    const resize = () => {
        if (window.scrollY > 120) header.dataset.compact = 'true';
        else if (window.scrollY < 20) delete header.dataset.compact;
    };
    window.addEventListener('scroll', resize, { passive: true });
    resize();
}

const mega = document.querySelector('[data-mega]');
if (mega) {
    const button = mega.querySelector('button');
    const set = (open) => {
        mega.dataset.open = open ? 'true' : 'false';
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    button.addEventListener('click', () => set(mega.dataset.open !== 'true'));
    mega.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            set(false);
            button.focus();
        }
    });
    mega.addEventListener('focusout', (e) => {
        if (!mega.contains(e.relatedTarget)) set(false);
    });
    mega.addEventListener('mouseleave', () => set(false));
    document.addEventListener('click', (e) => {
        if (!mega.contains(e.target)) set(false);
    });
}

const menu = document.querySelector('[data-site-menu]');
if (menu) {
    menu.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && menu.open) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
    document.addEventListener('click', (e) => {
        if (menu.open && !menu.contains(e.target)) menu.open = false;
    });
}

const toTop = document.querySelector('[data-to-top]');
const footer = document.querySelector('[data-site-footer]');
if (toTop && footer && 'IntersectionObserver' in window) {
    let footerSeen = false;
    const show = () => { toTop.hidden = !(footerSeen && window.scrollY > 200); };
    new IntersectionObserver(([entry]) => { footerSeen = entry.isIntersecting; show(); }).observe(footer);
    window.addEventListener('scroll', show, { passive: true });
    toTop.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
}
