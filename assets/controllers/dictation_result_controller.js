import { Controller } from '@hotwired/stimulus';
import { renderFeedback } from '../js/dictation_feedback.js';

export default class extends Controller {
    static values = { feedback: Object };

    connect() {
        const { copy, issues } = this.feedbackValue;
        renderFeedback(this.element, copy, issues);
    }
}
