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
 * Opens a resource's screenshots in a viewer.
 *
 * Progressive enhancement: each thumbnail is rendered server-side as a plain
 * link to the full-size image, which is what a visitor without JavaScript
 * gets. This module takes a plain click on a thumbnail and shows the images
 * in a large core modal instead, with previous and next buttons, a counter,
 * the arrow keys and (on touch screens) swiping. Core's modal keeps focus
 * inside it, closes on Escape and returns focus to the thumbnail.
 *
 * @module     local_oerexchange/screenshot_viewer
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Modal from 'core/modal';
import Pending from 'core/pending';
import Templates from 'core/templates';
import {get_string as getString} from 'core/str';
import Notification from 'core/notification';

/** @var {number} How far, in pixels, a finger must travel sideways to count as a swipe. */
const SWIPE_MIN = 50;

/**
 * The body of the viewer. Static markup only: every label, address and
 * alt text is set afterwards through DOM properties, never as HTML.
 *
 * @type {string}
 */
const BODY = '<div class="local-oerexchange-viewer">' +
    '<div class="local-oerexchange-viewer-stage" data-region="stage">' +
    '<button type="button" class="btn btn-light local-oerexchange-viewer-nav" data-action="prev"></button>' +
    '<img class="local-oerexchange-viewer-img" data-region="image" src="" alt="">' +
    '<button type="button" class="btn btn-light local-oerexchange-viewer-nav" data-action="next"></button>' +
    '</div>' +
    '<p class="local-oerexchange-viewer-counter text-muted text-center mt-2 mb-0" data-region="counter"' +
    ' aria-live="polite" aria-atomic="true"></p>' +
    '</div>';

/**
 * Open the viewer at one screenshot.
 *
 * @param {Array<{url: string, alt: string}>} shots every screenshot, in page order
 * @param {number} start index of the one to show first
 * @param {HTMLElement} trigger the thumbnail link, focused again on close
 * @return {Promise<void>}
 */
const open = async(shots, start, trigger) => {
    const pending = new Pending('local_oerexchange/screenshot_viewer:open');
    const [prevlabel, nextlabel, previcon, nexticon] = await Promise.all([
        getString('screenshotprev', 'local_oerexchange'),
        getString('screenshotnext', 'local_oerexchange'),
        Templates.renderPix('t/left', 'core'),
        Templates.renderPix('t/right', 'core'),
    ]);

    // No title here: core sets a title later, asynchronously and as HTML, so it
    // would overwrite the alt text that show() puts there as plain text.
    const modal = await Modal.create({
        body: BODY,
        large: true,
        scrollable: false,
        isVerticallyCentered: true,
        removeOnClose: true,
        returnElement: trigger,
    });
    modal.getModal()[0].classList.add('modal-xl', 'local-oerexchange-viewer-dialog');

    const root = modal.getRoot()[0];
    const title = modal.getTitle()[0];
    const image = root.querySelector('[data-region="image"]');
    const counter = root.querySelector('[data-region="counter"]');
    const prev = root.querySelector('[data-action="prev"]');
    const next = root.querySelector('[data-action="next"]');
    const several = shots.length > 1;

    prev.setAttribute('aria-label', prevlabel);
    next.setAttribute('aria-label', nextlabel);
    // The icons are core pix markup with no user data in them.
    prev.innerHTML = previcon;
    next.innerHTML = nexticon;
    prev.hidden = !several;
    next.hidden = !several;
    counter.hidden = !several;

    let current = start;

    /**
     * Show the screenshot at an index, wrapping round at either end.
     *
     * @param {number} index
     * @return {Promise<void>}
     */
    const show = async(index) => {
        current = (index + shots.length) % shots.length;
        const shot = shots[current];
        image.src = shot.url;
        image.alt = shot.alt;
        title.textContent = shot.alt;
        if (several) {
            counter.textContent = await getString('screenshotcounter', 'local_oerexchange', {
                n: current + 1,
                total: shots.length,
            });
            // Fetch the next one now, so stepping forward feels instant.
            (new Image()).src = shots[(current + 1) % shots.length].url;
        }
    };

    if (several) {
        prev.addEventListener('click', () => show(current - 1));
        next.addEventListener('click', () => show(current + 1));
        root.addEventListener('keydown', (e) => {
            if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) {
                return;
            }
            if (e.key === 'ArrowLeft') {
                e.preventDefault();
                show(current - 1);
            } else if (e.key === 'ArrowRight') {
                e.preventDefault();
                show(current + 1);
            }
        });

        const stage = root.querySelector('[data-region="stage"]');
        let startx = null;
        let starty = null;
        stage.addEventListener('touchstart', (e) => {
            startx = e.touches[0].clientX;
            starty = e.touches[0].clientY;
        }, {passive: true});
        stage.addEventListener('touchend', (e) => {
            if (startx === null) {
                return;
            }
            const dx = e.changedTouches[0].clientX - startx;
            const dy = e.changedTouches[0].clientY - starty;
            startx = null;
            if (Math.abs(dx) >= SWIPE_MIN && Math.abs(dx) > Math.abs(dy)) {
                show(dx < 0 ? current + 1 : current - 1);
            }
        });
    }

    await show(start);
    modal.show();
    pending.resolve();
};

/**
 * Take over clicks on the screenshot thumbnails, if this page has any.
 */
export const init = () => {
    const list = document.querySelector('[data-region="oerexchange-screenshots"]');
    if (!list) {
        return;
    }
    const links = [...list.querySelectorAll('a[data-index]')];
    const shots = links.map((link) => ({
        url: link.href,
        alt: link.querySelector('img')?.alt ?? '',
    }));

    list.addEventListener('click', (e) => {
        const link = e.target.closest('a[data-index]');
        // A middle click or a modified click still opens the image the
        // browser's way (a new tab, a download).
        if (!link || e.button !== 0 || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) {
            return;
        }
        e.preventDefault();
        open(shots, parseInt(link.dataset.index, 10), link).catch(Notification.exception);
    });
};
