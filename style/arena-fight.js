document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-arena-fight]');
    if (!button) return;

    const form = button.form;
    if (!form || form.dataset.arenaAnimating === 'true') {
        event.preventDefault();
        return;
    }

    event.preventDefault();
    form.dataset.arenaAnimating = 'true';
    form.querySelectorAll('button:not([data-arena-fight])').forEach((action) => {
        action.disabled = true;
    });

    const overlay = document.createElement('div');
    overlay.className = 'arena-impact-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Arena fight in progress');
    overlay.setAttribute('tabindex', '-1');

    const cloud = document.createElement('div');
    cloud.className = 'arena-impact-cloud';
    cloud.setAttribute('aria-hidden', 'true');

    ['BOOF!', 'BIFF!', 'BAMM!', 'BASH!'].forEach((word) => {
        const impact = document.createElement('span');
        impact.className = 'arena-impact-word';
        impact.textContent = word;
        cloud.append(impact);
    });

    overlay.append(cloud);
    document.body.append(overlay);
    overlay.focus();

    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.setTimeout(() => form.requestSubmit(button), reducedMotion ? 2350 : 2700);
}, true);
