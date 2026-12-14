/* edu-submenu-toggle: expand/collapse second-level menus on phones (see style.css, max-width 600px). */
(function () {
    var phone = window.matchMedia('(max-width: 600px)');
    var ITEM = 'li.wp-block-navigation-submenu';

    function set(item, open) {
        item.classList.toggle('open', open);
        var link = item.querySelector(':scope > a');
        if (link) {
            link.setAttribute('aria-expanded', open);
        }
    }

    // Listening on the document works however early this runs and whenever the menu is added.
    document.addEventListener('click', function (event) {
        if (!phone.matches || !event.target.closest) {
            return;
        }
        var entry = event.target.closest('li.wp-block-navigation-item');

        // The parent's own label or arrow, not the links or padding of its open submenu.
        if (entry && entry.matches(ITEM) && event.target.closest('ul') === entry.parentElement) {
            var item = entry;
            var link = event.target.closest('a[href]');
            var open = item.classList.contains('open');
            // A parent that is also a page: first tap expands, second tap follows the link.
            if (link && link.getAttribute('href') !== '#' && open) {
                return;
            }
            if (link) {
                event.preventDefault();
            }
            Array.prototype.forEach.call(item.parentElement.children, function (sibling) {
                if (sibling !== item && sibling.matches(ITEM)) {
                    set(sibling, false);
                }
            });
            set(item, !open);
        } else if (!entry) {
            document.querySelectorAll(ITEM + '.open').forEach(function (other) {
                set(other, false);
            });
        }
    });
})();
