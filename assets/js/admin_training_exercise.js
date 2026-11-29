(() => {
    const showKind = (part, kind) => {
        for (const fields of part.querySelectorAll('[data-kind]')) {
            fields.hidden = fields.dataset.kind !== kind;
        }
    };

    document.addEventListener('change', event => {
        const part = event.target.closest('[data-training-part]');
        if (part && event.target.matches('select')) {
            showKind(part, event.target.value);
        }
    });

    document.addEventListener('click', event => {
        const add = event.target.closest('[data-add-part]');
        if (add) {
            const collection = add.closest('[data-training-segments]');
            const items = collection.querySelector('[data-items]');
            const index = Number(collection.dataset.next);
            collection.dataset.next = index + 1;
            items.insertAdjacentHTML('beforeend', collection.dataset.prototype.replaceAll('__part__', index));
            const part = items.lastElementChild;
            const kind = add.dataset.addPart;
            part.querySelector('select').value = kind;
            showKind(part, kind);
            part.querySelector('[data-kind="' + kind + '"] :is(input, textarea)').focus();
        }

        const remove = event.target.closest('[data-remove-part]');
        if (remove) {
            remove.closest('[data-training-part]').remove();
        }
    });
})();
