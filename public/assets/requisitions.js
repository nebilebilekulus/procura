(function () {
    'use strict';
    const holder = document.getElementById('requisition-lines');
    if (!holder) return;

    function bind(row) {
        const product = row.querySelector('.product-select');
        const unit = row.querySelector('select[name="unit_id[]"]');
        const syncUnit = () => {
            const option = product.selectedOptions[0];
            if (option && option.dataset.unit) unit.value = option.dataset.unit;
        };
        product.addEventListener('change', syncUnit);
        syncUnit();
    }

    holder.querySelectorAll('.request-line').forEach(bind);
    holder.addEventListener('click', (event) => {
        const add = event.target.closest('.add-line');
        if (!add || !holder.contains(add)) return;

        const source = add.closest('.request-line');
        const clone = source.cloneNode(true);
        clone.querySelectorAll('input').forEach((input) => { input.value = ''; });
        clone.querySelectorAll('select').forEach((select) => { select.selectedIndex = 0; });

        const actions = clone.querySelector('.actions');
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'inline danger remove-line';
        remove.textContent = 'Ukloni stavku';
        remove.addEventListener('click', () => clone.remove());
        actions.appendChild(remove);

        holder.appendChild(clone);
        bind(clone);
    });
}());
