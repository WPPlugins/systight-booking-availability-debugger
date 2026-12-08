(function () {
    'use strict';

    var product = document.getElementById('wcbad-product');
    var resource = document.getElementById('wcbad-resource');
    var note = document.getElementById('wcbad-resource-note');
    if (!product || !resource || !window.WCBAD_ADMIN) {
        return;
    }

    function setNote(text) {
        if (note) note.textContent = text || '';
    }

    function loadResources() {
        var productId = product.value;
        resource.innerHTML = '<option value="0">None / not selected</option>';
        setNote('');
        if (!productId) return;

        var body = new URLSearchParams();
        body.append('action', 'wcbad_load_resources');
        body.append('nonce', window.WCBAD_ADMIN.nonce);
        body.append('product_id', productId);

        fetch(window.WCBAD_ADMIN.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        }).then(function (response) {
            return response.json();
        }).then(function (payload) {
            if (!payload || !payload.success) {
                setNote('Could not load resources.');
                return;
            }
            Object.keys(payload.data.resources || {}).forEach(function (id) {
                var option = document.createElement('option');
                option.value = id;
                option.textContent = payload.data.resources[id];
                resource.appendChild(option);
            });
            if (payload.data.assignment === 'automatic') {
                setNote('Automatic resource assignment is outside exact V1 attribution.');
            } else if (payload.data.assignment === 'customer') {
                setNote('Choose the same resource the customer would select.');
            } else {
                setNote('This product does not use resources.');
            }
        }).catch(function () {
            setNote('Could not load resources.');
        });
    }

    product.addEventListener('change', loadResources);
})();
