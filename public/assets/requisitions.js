(function () {
    'use strict';
    const holder = document.getElementById('requisition-lines');
    const add = document.getElementById('add-line');
    if (!holder || !add) return;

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

    bind(holder.querySelector('.request-line'));
    add.addEventListener('click', () => {
        const clone = holder.querySelector('.request-line').cloneNode(true);
        clone.querySelectorAll('input').forEach((input) => { input.value = ''; });
        clone.querySelectorAll('select').forEach((select) => { select.selectedIndex = 0; });
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'inline danger remove-line';
        remove.textContent = 'Ukloni stavku';
        remove.addEventListener('click', () => clone.remove());
        clone.appendChild(remove);
        holder.appendChild(clone);
        bind(clone);
    });
}());
