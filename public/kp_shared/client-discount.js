/**
 * Окно оплаты генератора КП: показывает сумму со скидкой клиента (раздел «Скидки клиентам»).
 * Скидку считает сервер. В запрос на оплату по-прежнему уходит полная сумма КП.
 */
window.KpClientDiscount = {
    async show(app, amountElement) {
        if (!amountElement) return;

        let note = document.getElementById('payDiscountNote');
        if (!note) {
            note = document.createElement('div');
            note.id = 'payDiscountNote';
            note.style.cssText = 'font-size:12px; color:#15803d; font-weight:600;';
            amountElement.insertAdjacentElement('afterend', note);
        }
        note.textContent = '';

        const offerId = app.state.editOfferId;
        if (!offerId) return;

        try {
            const response = await fetch(`/client-discounts/offer/${encodeURIComponent(offerId)}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            const json = response.ok ? await response.json() : {};
            if (app.state.editOfferId !== offerId) return;
            if (json.error) {
                note.style.color = '#b91c1c';
                note.textContent = `Скидка клиента не посчитана. ${json.error}`;
                return;
            }

            const discount = json.discount;
            if (!discount) return;
            const format = (amount) => app.formatAmountByCurrency(amount, discount.payable_currency);
            amountElement.textContent = format(discount.payable)
                + (discount.payable > 0 ? app.formatCardChargeHint(discount.payable, discount.payable_currency) : '');
            note.style.color = '#15803d';
            note.textContent = `Цена ${format(discount.payable_before)}, скидка клиента −${format(discount.payable_before - discount.payable)}`;
        } catch (error) {
            console.error('Не удалось загрузить скидку клиента', error);
        }
    },
};
