import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.data('consoleShell', () => ({
    open: false,

    init() {
        this.revealActive();

        const desktop = window.matchMedia('(min-width: 1024px)');
        desktop.addEventListener('change', (event) => {
            if (event.matches) {
                this.close(false);
            }
        });
    },

    revealActive() {
        const nav = this.$refs.nav;
        const active = nav?.querySelector('[aria-current="page"]');

        if (active) {
            nav.scrollTop = Math.max(0, active.offsetTop - nav.offsetTop - nav.clientHeight / 2);
        }
    },

    show() {
        this.open = true;
        document.documentElement.style.overflow = 'hidden';
        this.$nextTick(() => {
            this.revealActive();
            this.$refs.closeButton?.focus();
        });
    },

    close(restoreFocus = true) {
        if (! this.open) {
            return;
        }

        this.open = false;
        document.documentElement.style.overflow = '';

        if (restoreFocus) {
            this.$refs.toggle?.focus();
        }
    },
}));

Alpine.start();
