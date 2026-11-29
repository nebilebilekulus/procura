(function () {
    'use strict';
    const holder = document.getElementById('requisition-lines');
    if (!holder) return;

    function bind(row) {
        const search = row.querySelector('.product-search');
        const productId = row.querySelector('.product-id');
        const suggestions = row.querySelector('.product-suggestions');
        const unit = row.querySelector('select[name="unit_id[]"]');
        let requestNumber = 0;
        let timer = null;

        function closeSuggestions() {
            suggestions.hidden = true;
            search.setAttribute('aria-expanded', 'false');
        }

        function selectProduct(item) {
            productId.value = item.id;
            search.value = (item.sku ? item.sku + ' · ' : '') + item.name;
            search.setCustomValidity('');
            unit.value = item.base_unit_id;
            closeSuggestions();
        }

        function show(items) {
            suggestions.replaceChildren();
            if (!items.length) {
                const empty = document.createElement('div');
                empty.className = 'muted';
                empty.textContent = 'Nema odgovarajućih proizvoda.';
                suggestions.appendChild(empty);
            } else {
                items.forEach((item) => {
                    const option = document.createElement('button');
                    option.type = 'button';
                    option.className = 'product-suggestion';
                    option.setAttribute('role', 'option');
                    option.textContent = (item.sku ? item.sku + ' · ' : '') + item.name + ' (' + item.unit_symbol + ')';
                    option.addEventListener('click', () => selectProduct(item));
                    suggestions.appendChild(option);
                });
            }
            suggestions.hidden = false;
            search.setAttribute('aria-expanded', 'true');
        }

        search.addEventListener('input', () => {
            productId.value = '';
            search.setCustomValidity('Izaberite proizvod iz ponuđenih rezultata.');
            unit.value = '';
            clearTimeout(timer);
            const query = search.value.trim();
            if (query.length < 2) {
                closeSuggestions();
                return;
            }
            const currentRequest = ++requestNumber;
            timer = setTimeout(async () => {
                try {
                    const response = await fetch('/api/requisition-products?q=' + encodeURIComponent(query), {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin'
                    });
                    if (!response.ok) throw new Error('search failed');
                    const data = await response.json();
                    if (currentRequest === requestNumber && query === search.value.trim()) {
                        show(Array.isArray(data.items) ? data.items : []);
                    }
                } catch (_) {
                    if (currentRequest === requestNumber) show([]);
                }
            }, 180);
        });

        search.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' && !suggestions.hidden) {
                event.preventDefault();
                suggestions.querySelector('button')?.focus();
            } else if (event.key === 'Escape') {
                closeSuggestions();
            }
        });
        search.addEventListener('blur', () => setTimeout(closeSuggestions, 120));
    }

    holder.querySelectorAll('.request-line').forEach(bind);
    holder.closest('form')?.addEventListener('submit', (event) => {
        const incomplete = Array.from(holder.querySelectorAll('.request-line')).find((row) => {
            const id = row.querySelector('.product-id');
            const search = row.querySelector('.product-search');
            if (!id.value) search.setCustomValidity('Izaberite proizvod iz ponuđenih rezultata.');
            return !id.value;
        });
        if (incomplete) {
            event.preventDefault();
            incomplete.querySelector('.product-search').reportValidity();
        }
    });

    holder.addEventListener('click', (event) => {
        const remove = event.target.closest('.remove-line');
        if (remove && holder.contains(remove)) {
            remove.closest('.request-line').remove();
            return;
        }
        const add = event.target.closest('.add-line');
        if (!add || !holder.contains(add)) return;

        const source = add.closest('.request-line');
        const clone = source.cloneNode(true);
        clone.querySelectorAll('input').forEach((input) => {
            input.value = '';
            input.setCustomValidity('');
        });
        clone.querySelectorAll('select').forEach((select) => { select.selectedIndex = 0; });
        clone.querySelectorAll('.product-suggestions').forEach((list) => {
            list.replaceChildren();
            list.hidden = true;
        });
        clone.querySelectorAll('.remove-line').forEach((button) => button.remove());

        const actions = clone.querySelector('.actions');
        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'inline danger remove-line';
        removeButton.textContent = 'Ukloni stavku';
        actions.appendChild(removeButton);

        holder.appendChild(clone);
        bind(clone);
    });
}());

