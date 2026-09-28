/* JOVION AI Assistant — upsell surfaces.
 *
 * Two small behaviours that used to be raw <script> tags in pro-upsell.php:
 * opening the external submenu link in a new tab, and remembering a dismissed
 * welcome notice. The wordpress.org review asked for scripts to be enqueued,
 * and the first of the two could not have been converted in place at all — it
 * printed on admin_footer, which fires after the footer scripts have gone out.
 *
 * Both are global (the submenu link and the notice appear outside JOVION's own
 * screens) and both no-op when their elements are absent, so this is safe to
 * load on any admin page.
 */
(function () {
    'use strict';

    // Submenu link -> new tab.
    (function () {
        var links = document.querySelectorAll('#toplevel_page_jovion-assistant .wp-submenu a');
        for (var i = 0; i < links.length; i++) {
            if (links[i].href.indexOf('jovionwp.com') !== -1) {
                links[i].target = '_blank';
                links[i].rel = 'noopener';
            }
        }
    })();

    // Welcome notice dismissal.
    (function () {
        var notices = document.querySelectorAll('.jovion-pro-notice');
        for (var i = 0; i < notices.length; i++) {
            notices[i].addEventListener('click', function (event) {
                if (!event.target || !event.target.classList.contains('notice-dismiss')) return;
                var url = this.getAttribute('data-dismiss-url');
                // Fire and forget: the notice is already gone from the
                // page, this only stops it coming back.
                if (url) { fetch(url, { credentials: 'same-origin' }); }
            });
        }
    })();
})();
