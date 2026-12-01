import { Controller } from '@hotwired/stimulus';

/**
 * Suggests an operation type as the description is typed. The rules are
 * rendered by the server from the same predictor used by OFX imports, so both
 * paths agree on keywords and on which user-defined types exist.
 */
export default class extends Controller {
    static targets = ['description', 'operationType'];
    static values = { rules: Array };

    connect() {
        if (!this.operationTypeTarget.value) {
            this.predict();
        }
    }

    predict() {
        const description = normalize(this.descriptionTarget.value);
        if ('' === description) {
            return;
        }

        const rule = this.rulesValue.find(({ keywords }) => keywords.some(
            (keyword) => containsWord(description, normalize(keyword)),
        ));
        if (!rule) {
            return;
        }

        const option = this.findOption(rule.type);
        if (option) {
            this.operationTypeTarget.value = option.value;
        }
    }

    findOption(type) {
        const target = normalize(type);
        const options = Array.from(this.operationTypeTarget.options)
            .filter((option) => '' !== option.value);

        const exact = options.find((option) => normalize(option.textContent) === target);
        if (exact) {
            return exact;
        }

        return options
            .filter((option) => normalize(option.textContent).startsWith(`${target} `))
            .sort((a, b) => normalize(a.textContent).length - normalize(b.textContent).length)[0];
    }
}

function containsWord(haystack, needle) {
    if ('' === needle) {
        return false;
    }

    const escaped = needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

    return new RegExp(`(?:^|\\s)${escaped}(?=\\s|$)`).test(haystack);
}

function normalize(value) {
    return value
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}
