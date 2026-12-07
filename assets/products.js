(function () {
    'use strict';
    var dialog = document.getElementById('agneovo-duplicate-product-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    var form = dialog.querySelector('form');
    var previousFocus;
    var languagePanel = form.querySelector('.agneovo-product-copy-languages');
    var languageList = form.querySelector('.agneovo-product-copy-language-list');
    var validation = form.querySelector('.agneovo-product-copy-validation');
    var submit = form.querySelector('button[type="submit"]');
    var categoryPanel = form.querySelector('.agneovo-product-copy-categories');
    var categoryList = form.querySelector('.agneovo-product-copy-category-list');
    var categoryValidation = form.querySelector('.agneovo-product-copy-category-validation');
    if (!categoryPanel || !categoryList || !categoryValidation) return;


    function sync() {
        var selected = form.querySelector('input[name="scope"]:checked').value === 'selected';
        languagePanel.hidden = !selected;
        languagePanel.disabled = !selected;
        var empty = selected && !languageList.querySelector('input:checked');
        validation.hidden = !empty;
        var chooseCategories = form.querySelector('input[name="category_mode"]:checked').value === 'selected';
        categoryPanel.hidden = !chooseCategories;
        categoryPanel.disabled = !chooseCategories;
        var emptyCategories = chooseCategories && !categoryList.querySelector('input:checked');
        categoryValidation.hidden = !emptyCategories;
        submit.disabled = !!empty || !!emptyCategories || form.getAttribute('aria-busy') === 'true';
    }
    document.addEventListener('click', function (event) {
        var link = event.target.closest('a.agneovo-duplicate-product');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        var data;
        try { data = JSON.parse(link.getAttribute('data-agneovo-copy')); } catch (error) { return; }
        if (!data || !data.id || !data.languages) return;
        form.reset();
        form.removeAttribute('aria-busy');
        form.elements.post.value = data.id;
        form.elements._wpnonce.value = data.nonce;
        form.querySelector('.agneovo-product-copy-name').textContent = data.title;
        languageList.replaceChildren();
        Object.keys(data.languages).forEach(function (slug) {
            var label = document.createElement('label');
            var input = document.createElement('input');
            input.type = 'checkbox'; input.name = 'languages[]'; input.value = slug;
            input.checked = slug === data.current;
            label.appendChild(input);
            label.appendChild(document.createTextNode(' ' + data.languages[slug].name + ' (' + slug + ')'));
            languageList.appendChild(label);
        });
        categoryList.replaceChildren();
        Object.keys(data.categories || {}).forEach(function (id) {
            var label = document.createElement('label');
            var input = document.createElement('input');
            input.type = 'checkbox'; input.name = 'categories[]'; input.value = id;
            label.appendChild(input);
            label.appendChild(document.createTextNode(' ' + data.categories[id]));
            categoryList.appendChild(label);
        });
        previousFocus = link;
        submit.disabled = false;
        sync();
        dialog.showModal();
        form.querySelector('input[name="scope"]:checked').focus();
        event.preventDefault();
    });
    form.addEventListener('change', sync);
    form.addEventListener('submit', function (event) {
        sync();
        if (submit.disabled) { event.preventDefault(); return; }
        form.setAttribute('aria-busy', 'true');
        // Prevent repeated submission without disabling the successful form fields.
        submit.disabled = true;
    });
    form.querySelector('.agneovo-product-copy-cancel').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('close', function () {
        form.removeAttribute('aria-busy');
        if (previousFocus && previousFocus.isConnected) previousFocus.focus();
    });
    window.addEventListener('pageshow', function () { form.removeAttribute('aria-busy'); sync(); });
}());
