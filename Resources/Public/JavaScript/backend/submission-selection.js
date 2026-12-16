/**
 * Selection actions of the "Form submissions" backend module: export or delete the checked
 * submissions of one form group. Selection itself is handled by @typo3/backend/multi-record-selection.js.
 * The server validates every uid again.
 */
import RegularEvent from '@typo3/core/event/regular-event.js';
import { MultiRecordSelectionAction } from '@typo3/backend/multi-record-selection-action.js';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';

const submit = (configuration, uids) => {
  const form = document.createElement('form');
  form.method = 'post';
  form.action = configuration.url;
  form.hidden = true;
  const fields = { id: configuration.id, form: configuration.form, returnPage: configuration.returnPage };
  Object.entries(fields).forEach(([name, value]) => form.append(Object.assign(document.createElement('input'), { type: 'hidden', name, value })));
  uids.forEach((uid) => form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'uids[]', value: uid })));
  document.body.append(form);
  form.submit();
  form.remove();
};

new RegularEvent('multiRecordSelection:action:siteforms-export', (event) => {
  event.preventDefault();
  const uids = MultiRecordSelectionAction.getEntityIdentifiers(event.detail);
  if (uids.length) {
    submit(event.detail.configuration, uids);
  }
}).bindTo(document);

new RegularEvent('multiRecordSelection:action:siteforms-delete', (event) => {
  event.preventDefault();
  const configuration = event.detail.configuration;
  const uids = MultiRecordSelectionAction.getEntityIdentifiers(event.detail);
  if (!uids.length) {
    return;
  }
  const modal = Modal.confirm(
    configuration.title,
    configuration.content.replace('%d', String(uids.length)),
    SeverityEnum.warning,
    [
      { text: configuration.cancel, active: true, btnClass: 'btn-default', name: 'cancel' },
      { text: configuration.ok, btnClass: 'btn-warning', name: 'delete' },
    ],
  );
  modal.addEventListener('button.clicked', (clickEvent) => {
    if (clickEvent.target.getAttribute('name') === 'delete') {
      submit(configuration, uids);
    }
    modal.hideModal();
  });
}).bindTo(document);
