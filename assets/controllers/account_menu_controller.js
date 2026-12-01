import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button', 'panel'];

    connect() {
        this.desktop = window.matchMedia('(min-width: 992px)');
        this.desktop.addEventListener('change', this.close);
        // The entire header and its attached panel are one continuous hover area.
        this.navbar = this.element.closest('nav');
        this.navbar.addEventListener('pointerleave', this.leaveNavbar);
    }

    disconnect() {
        this.desktop.removeEventListener('change', this.close);
        this.navbar.removeEventListener('pointerleave', this.leaveNavbar);
    }

    hover(event) {
        if (event.pointerType === 'mouse' && this.desktop.matches && this.panelTarget.hidden) {
            this.setOpen(true);
            this.openedByHover = true;
        }
    }

    leaveNavbar = (event) => {
        if (event.pointerType === 'mouse' && this.openedByHover && !this.element.contains(document.activeElement)) {
            this.close();
        }
    };

    toggle() {
        this.setOpen(this.panelTarget.hidden);
    }

    escape(event) {
        if (!this.panelTarget.hidden) {
            event.preventDefault();
            this.close();
            this.buttonTarget.focus();
        }
    }

    outsideClick(event) {
        if (!this.panelTarget.hidden && !this.element.contains(event.target)) {
            this.close();
        }
    }

    leaveFocus(event) {
        if (!this.element.contains(event.relatedTarget)) {
            this.close();
        }
    }

    close = () => this.setOpen(false);

    setOpen(open) {
        this.openedByHover = false;
        this.panelTarget.hidden = !open;
        this.buttonTarget.setAttribute('aria-expanded', String(open));
    }
}
