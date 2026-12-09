// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Turns the "Join class" button on when the join window opens, without a page reload.
 *
 * Time is compared against the server's clock (sent with the card), not the
 * student's own clock, so a wrong device clock cannot open or close the button.
 *
 * @module     block_fajrnextclass/countdown
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define("block_fajrnextclass/countdown", [], function() {
    "use strict";

    var SELECTOR = '[data-region="fajr-nextclass"]';
    var CHECKEVERY = 15000;

    /**
     * Set up one card.
     *
     * @param {HTMLElement} card
     */
    var setup = function(card) {
        if (card.getAttribute('data-fajr-ready')) {
            return;
        }
        card.setAttribute('data-fajr-ready', '1');

        var joinOpens = parseInt(card.getAttribute('data-joinopens'), 10);
        var serverNow = parseInt(card.getAttribute('data-servernow'), 10);
        var link = card.querySelector('[data-region="join-link"]');
        var disabled = card.querySelector('[data-region="join-disabled"]');
        var note = card.querySelector('[data-region="join-note"]');
        if (!joinOpens || !serverNow || !link || !disabled || !link.hasAttribute('hidden')) {
            // Already active, or nothing to switch.
            return;
        }

        // How far the device clock is from the server clock, in seconds.
        var offset = serverNow - Math.floor(Date.now() / 1000);

        var check = function() {
            var now = Math.floor(Date.now() / 1000) + offset;
            if (now < joinOpens) {
                return;
            }
            window.clearInterval(timer);
            link.removeAttribute('hidden');
            disabled.setAttribute('hidden', 'hidden');
            if (note) {
                note.setAttribute('hidden', 'hidden');
            }
            card.classList.add('fajr-hero-ready');
        };
        var timer = window.setInterval(check, CHECKEVERY);
        check();
    };

    /**
     * Initialise every card on the page.
     */
    var init = function() {
        var cards = document.querySelectorAll(SELECTOR);
        Array.prototype.forEach.call(cards, setup);
    };

    return {
        init: init
    };
});
