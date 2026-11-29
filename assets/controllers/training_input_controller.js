import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    capitalize(event) {
        if (event.isComposing) return;

        const input = event.target;
        const value = input.value.replace(/^(\s*)(\p{L})/u, (_, space, letter) => space + letter.toLocaleUpperCase('fr'));
        if (value === input.value) return;

        const { selectionStart, selectionEnd, selectionDirection } = input;
        const delta = value.length - input.value.length;
        input.value = value;
        input.setSelectionRange(selectionStart + delta, selectionEnd + delta, selectionDirection);
    }
}
