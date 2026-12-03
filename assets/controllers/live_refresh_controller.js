import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/* Re-renders the live component inside when the server publishes on its Mercure topic (worker progress, other tabs). */
export default class extends Controller {
    static values = { url: String };

    async connect() {
        const component = await getComponent(this.element.querySelector('[data-controller~="live"]'));
        this.source = new EventSource(this.urlValue);
        this.source.onmessage = () => component.render();
    }

    disconnect() {
        this.source?.close();
    }
}
