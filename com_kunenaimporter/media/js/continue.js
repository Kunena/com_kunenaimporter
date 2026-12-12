/**
 * Kunena Importer: a page of a running import or mapping asks for the next batch by itself.
 *
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 */
document.addEventListener('DOMContentLoaded', () => {
  const page = document.querySelector('[data-kunenaimporter-continue]');

  if (!page) {
    return;
  }

  // The address is the one of this site (made by the view): never follow another one.
  const url = new URL(page.dataset.kunenaimporterContinue, window.location.href);

  if (url.origin !== window.location.origin) {
    return;
  }

  window.setTimeout(() => {
    window.location.assign(url.href);
  }, 500);
});
