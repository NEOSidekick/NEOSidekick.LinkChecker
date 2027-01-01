(() => {
    const module = document.querySelector('.link-checker-module');
    const dialog = module.querySelector('.link-checker-confirm');
    const positionKey = 'NEOSidekick.LinkChecker.position';
    let busy = false;
    let pendingForm = null;

    // Every action loads the page anew. Keep the open groups and the scroll position, so editors can go on where they were.
    const rememberPosition = () => {
        const openGroups = [...module.querySelectorAll('.link-checker-group[open]')].map(group => group.dataset.key);
        try {
            sessionStorage.setItem(positionKey, JSON.stringify({openGroups, scrollY: window.scrollY}));
        } catch {
            // Without storage the page just opens at the top.
        }
    };

    const restorePosition = () => {
        let position = null;
        try {
            position = JSON.parse(sessionStorage.getItem(positionKey));
            sessionStorage.removeItem(positionKey);
        } catch {
            return;
        }
        if (!position) return;
        module.querySelectorAll('.link-checker-group').forEach((group) => {
            group.open = position.openGroups.includes(group.dataset.key);
        });
        window.scrollTo(0, position.scrollY);
    };

    const setBusy = (element) => {
        busy = true;
        element.setAttribute('aria-busy', 'true');
    };

    module.addEventListener('submit', (event) => {
        const form = event.target;
        if (busy) {
            event.preventDefault();
            return;
        }
        if (form.dataset.confirmTitle && pendingForm !== form) {
            event.preventDefault();
            pendingForm = form;
            dialog.querySelector('.link-checker-confirm__title').textContent = form.dataset.confirmTitle;
            dialog.querySelector('.link-checker-confirm__message').textContent = form.dataset.confirmMessage;
            dialog.querySelector('.link-checker-confirm__submit').textContent = form.dataset.confirmSubmit;
            dialog.showModal();
            return;
        }
        rememberPosition();
        setBusy(form.querySelector('button'));
    });

    dialog.addEventListener('close', () => {
        pendingForm = null;
    });
    dialog.querySelector('.link-checker-confirm__cancel').addEventListener('click', () => dialog.close());
    dialog.querySelector('.link-checker-confirm__submit').addEventListener('click', () => {
        const form = pendingForm;
        form.requestSubmit();
        dialog.close();
    });

    module.addEventListener('click', (event) => {
        const link = event.target.closest('.link-checker-filter__button, .link-checker-secondary-action, .link-checker-load-more__button');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey) return;
        if (link.matches('.link-checker-load-more__button')) rememberPosition();
        module.querySelector('.link-checker-results')?.setAttribute('aria-busy', 'true');
    });

    // The browser can bring back the page as it was left, including the busy state.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        busy = false;
        module.querySelectorAll('[aria-busy]').forEach(element => element.removeAttribute('aria-busy'));
    });

    restorePosition();
})();
