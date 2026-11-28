import { Controller } from '@hotwired/stimulus';

/* Copy a value (e.g. the EN sha to put in EN-Revision). */
export default class extends Controller {
    static values = { text: String };

    async copy() {
        await navigator.clipboard.writeText(this.textValue);
        const label = this.element.textContent;
        this.element.textContent = 'Copié';
        setTimeout(() => { this.element.textContent = label; }, 1200);
    }
}
