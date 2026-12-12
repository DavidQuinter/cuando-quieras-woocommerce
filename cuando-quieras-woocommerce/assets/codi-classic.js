(function ($) {
    function refresh() {
        const billing = document.querySelector('#billing_phone');
        for (const label of document.querySelectorAll('.cqwc-billing-phone')) {
            if (billing) label.textContent = billing.value;
        }
        for (const alternate of document.querySelectorAll('.cqwc-alternate')) {
            alternate.hidden = !alternate.closest('fieldset').querySelector('[value="alternate"]:checked');
        }
    }

    $(document.body).on('updated_checkout', refresh)
        .on('input change', '#billing_phone, [name="cqwc_phone_choice"]', refresh);
    $(refresh);
})(window.jQuery);
