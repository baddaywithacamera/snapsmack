/**
 * TURDPRESS -- every "Log In" is a joke. Nothing is sent, read or kept.
 *
 * The values typed into the two fields are never read: this file only looks
 * at whether the button was pressed. No network request is made here at all.
 *
 * THE JOKES ARE SEAN'S PICK (room, 2026-12-04): Code's drafts 1-8 and 10,
 * plus the PM's additions, twenty in all. They loop in order.
 */
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
(function () {
    'use strict';
    var jokes = [
        "ERROR: The password you entered is incorrect. So is your haircut.",
        "ERROR: Too many failed login attempts. Please try again in 2009.",
        "ERROR: Two-ply authentication required.",
        "ERROR: Your account has been flushed.",
        "ERROR: Cookies are disabled in your browser. We ate them anyway.",
        "ERROR: Invalid username. Did you mean \"admin\"? Everyone means \"admin\".",
        "ERROR: This login requires PHP 4. Please downgrade your expectations.",
        "ERROR: Database connection established. Unfortunately, it wants to see other people.",
        "ERROR: Hello, Dolly. Goodbye, password.",
        "ERROR: Your session has expired. So has the milk in your fridge.",
        "ERROR: Plugin \"Hello Dolly\" has crashed. Dolly sends her regards.",
        "ERROR: Something went wrong. We have logged this in a file nobody reads.",
        "ERROR: Password must contain one uppercase letter, one number, one emoji and a sincere apology.",
        "ERROR: The server is experiencing a high volume of shit. Please hold.",
        "ERROR: Your theme is not compatible with this century.",
        "ERROR: Update available. Updating will break everything. Update now?",
        "ERROR: Login failed successfully.",
        "ERROR: You have 47 pending plugin updates and one pending existential crisis.",
        "ERROR: Access denied. Have you tried turning your blog off and never turning it back on?",
        "ERROR: You are not authorized to view this page. Neither are we. Nobody is. It's TURDPRESS."
    ];
    var button = document.getElementById('tp-submit');
    var box = document.getElementById('tp-error');
    if (!button || !box) return;
    // SS-1781: the site owner's own jokes, one per line in the skin settings,
    // printed by index.php as a JSON list on the box. If there are any, ONLY
    // they are shown, looping in order; otherwise the built-in list above.
    // Shown with textContent like the built-ins, so no HTML in them renders.
    try {
        var own = JSON.parse(box.getAttribute('data-jokes') || '[]');
        if (Array.isArray(own)) {
            own = own.filter(function (j) { return typeof j === 'string' && j.trim() !== ''; });
            if (own.length) jokes = own;
        }
    } catch (e) { /* unreadable list: keep the built-in jokes */ }
    var next = 0;
    button.addEventListener('click', function () {
        box.textContent = jokes[next % jokes.length];
        box.hidden = false;
        next += 1;
    });
})();
// ===== SNAPSMACK EOF =====
