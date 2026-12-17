/**
 * Collapsible form panels of the "Form submissions" backend module, like the tables of the
 * "Records" module. See README.md.
 */
import 'bootstrap';
import Icons from '@typo3/backend/icons.js';
import PersistentStorage from '@typo3/backend/storage/persistent.js';
import RegularEvent from '@typo3/core/event/regular-event.js';

const STORAGE_KEY = 'moduleData.siteforms_submissions.collapsedForms';

const update = (event, collapsed) => {
  const group = event.target.closest('[data-siteforms-form]');
  if (group !== event.target) {
    return;
  }
  const toggle = document.querySelector(`.t3js-siteforms-toggle-group[aria-controls="${group.id}"]`);
  const icon = toggle?.querySelector('.t3js-icon');
  if (icon) {
    Icons.getIcon(collapsed ? 'actions-view-list-expand' : 'actions-view-list-collapse', Icons.sizes.small).then((markup) => {
      icon.replaceWith(document.createRange().createContextualFragment(markup));
    });
  }
  const state = PersistentStorage.isset(STORAGE_KEY) ? PersistentStorage.get(STORAGE_KEY) : {};
  PersistentStorage.set(STORAGE_KEY, { ...state, [group.dataset.siteformsForm]: collapsed ? 1 : 0 });
};

new RegularEvent('hide.bs.collapse', (event) => update(event, true)).bindTo(document);
new RegularEvent('show.bs.collapse', (event) => update(event, false)).bindTo(document);
