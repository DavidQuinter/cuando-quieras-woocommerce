(function () {
    const { createElement: el, useEffect, useState } = window.wp.element;
    const title = 'Pago con CoDi';
    const description = 'Al hacer tu pedido recibirás una solicitud para aprobar el pago en tu app bancaria.';
    const method = 'cuando_quieras';

    function Content({ billing, eventRegistration, emitResponse }) {
        const billingPhone = billing?.billingAddress?.phone ?? '';
        const [choice, setChoice] = useState('billing');
        const [alternate, setAlternate] = useState('');
        const { onPaymentSetup } = eventRegistration;
        const { responseTypes } = emitResponse;
        useEffect(() => onPaymentSetup(() => {
            const phone = (choice === 'billing' ? billingPhone : alternate).trim().replace(/[ ().-]/g, '');
            if (!/^(?:\+?52)?[1-9]\d{9}$/.test(phone)) {
                return {
                    type: responseTypes.ERROR,
                    message: 'Elige un teléfono válido de México de 10 dígitos para recibir el cobro CoDi.',
                };
            }
            return {
                type: responseTypes.SUCCESS,
                meta: { paymentMethodData: { cqwc_phone_choice: choice, cqwc_phone_alternate: choice === 'alternate' ? alternate : '' } },
            };
        }), [onPaymentSetup, responseTypes, billingPhone, alternate, choice]);

        return el('fieldset', null,
            el('legend', null, '¿A qué número enviamos la solicitud de pago?'),
            el('p', null, el('label', null,
                el('input', { type: 'radio', name: 'cqwc-blocks-phone', checked: choice === 'billing', onChange: () => setChoice('billing') }),
                ' Teléfono de facturación' + (billingPhone ? ' ' + billingPhone : ''))),
            el('p', null, el('label', null,
                el('input', { type: 'radio', name: 'cqwc-blocks-phone', checked: choice === 'alternate', onChange: () => setChoice('alternate') }),
                ' Usar otro número')),
            choice === 'alternate' && el('p', null, el('label', null, 'Teléfono para CoDi ',
                el('input', { type: 'tel', autoComplete: 'tel', maxLength: 32, value: alternate, onChange: event => setAlternate(event.target.value) }))),
            el('p', null, description));
    }

    window.wc.wcBlocksRegistry.registerPaymentMethod({
        name: method,
        label: el('span', null, title),
        ariaLabel: title,
        content: el(Content),
        edit: el('p', null, description),
        canMakePayment: () => true,
        supports: { features: ['products'] },
    });
})();
