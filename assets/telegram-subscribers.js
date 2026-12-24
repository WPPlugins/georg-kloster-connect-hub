/* global jQuery, wp, gkchSubscriberAdmin */
(function ($) {
    'use strict';
    $(function () {
        const dialog = document.getElementById('gkch-personal-dialog');
        if (!dialog) return;
        const form = dialog.querySelector('form');
        const status = $('#gkch-personal-search-status');
        let photoFrame;
        $(document).on('click', '.gkch-personal-open', function () {
            form.reset();
            $('#gkch-personal-id').val($(this).data('id'));
            $('#gkch-personal-recipient').text($(this).data('name'));
            $('#gkch-personal-photo-name').text('');
            $('#gkch-personal-content').find('option:not(:first)').remove();
            status.text('');
            // WordPress opens its media picker outside the dialog element.
            dialog.show();
            $('#gkch-personal-text').trigger('focus');
        });
        $('#gkch-personal-cancel').on('click', function () { dialog.close(); });
        $(form).on('submit', function () { $(form).find('button[type="submit"]').prop('disabled', true); });
        $('#gkch-personal-photo-select').on('click', function () {
            if (!photoFrame) {
                photoFrame = wp.media({ title: gkchSubscriberAdmin.selectPhoto, button: { text: gkchSubscriberAdmin.usePhoto }, library: { type: 'image' }, multiple: false });
                photoFrame.on('select', function () {
                    const image = photoFrame.state().get('selection').first().toJSON();
                    if (!['image/jpeg', 'image/png'].includes(image.mime)) { window.alert(gkchSubscriberAdmin.invalidPhoto); return; }
                    $('#gkch-personal-photo').val(image.id);
                    $('#gkch-personal-photo-name').text(image.filename || image.title);
                });
            }
            photoFrame.open();
        });
        $('#gkch-personal-photo-clear').on('click', function () { $('#gkch-personal-photo').val(''); $('#gkch-personal-photo-name').text(''); });
        $('#gkch-personal-search').on('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); $('#gkch-personal-find').trigger('click'); } });
        $('#gkch-personal-find').on('click', function () {
            const button = $(this);
            const select = $('#gkch-personal-content');
            button.prop('disabled', true);
            status.text('…');
            $.getJSON(gkchSubscriberAdmin.ajaxUrl, { action: 'gkch_telegram_find_content', nonce: gkchSubscriberAdmin.nonce, term: $('#gkch-personal-search').val() })
                .done(function (response) {
                    select.find('option:not(:first)').remove();
                    if (!response.success || !response.data.length) { status.text(gkchSubscriberAdmin.noResults); return; }
                    response.data.forEach(function (item) { select.append($('<option>').val(item.id).text(item.title)); });
                    select.prop('selectedIndex', 1);
                    status.text('');
                })
                .fail(function () { status.text(gkchSubscriberAdmin.error); })
                .always(function () { button.prop('disabled', false); });
        });
    });
})(jQuery);
