define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (config, element) {
        var root = $(element),
            flow = root.find('[data-role=flow]'),
            message = root.find('[data-role=result]'),
            preview = root.find('[data-role=preview]'),
            square = root.find('[data-role=square]'),
            checked = root.find('[data-role=checked]'),
            verify = root.find('[data-role=verify]'),
            confirm = root.find('[data-role=confirm]'),
            failure = $t('Request failed. Reload the order and check its payment history.'),
            token;

        function reset() {
            token = null;
            message.text('');
            checked.prop('checked', false);
            preview.prop('hidden', true);
            confirm.prop('disabled', true);
        }

        function submit(operation) {
            var data = {
                form_key: window.FORM_KEY,
                order_id: root.attr('data-order-id'),
                operation: operation,
                flow: flow.val().trim(),
                square_checked: checked.prop('checked') ? '1' : '0',
                token: token
            };

            reset();
            root.prop('disabled', true);
            $.ajax({url: root.attr('data-url'), type: 'POST', dataType: 'json', data: data, showLoader: true})
                .done(function (response) {
                    if (!response.success) {
                        message.text(response.message || failure);
                    } else if (operation === 'confirm') {
                        window.location.reload();
                    } else {
                        token = response.token;
                        message.text(response.message);
                        square.prop('hidden', !response.square);
                        confirm.prop('disabled', response.square);
                        preview.prop('hidden', false);
                    }
                })
                .fail(function () {
                    message.text(failure);
                })
                .always(function () {
                    root.prop('disabled', false);
                });
        }

        flow.on('input', reset);
        checked.on('change', function () {
            confirm.prop('disabled', !this.checked);
        });
        verify.on('click', function () {
            submit('verify');
        });
        confirm.on('click', function () {
            submit('confirm');
        });
    };
});
