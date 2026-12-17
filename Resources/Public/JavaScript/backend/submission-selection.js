/**
 * Actions of the "Form submissions" backend module: export or delete the checked submissions of
 * one form group, and "Delete old submissions" from the docheader. Selection itself is handled by
 * @typo3/backend/multi-record-selection.js. The server validates every request again.
 */
import RegularEvent from '@typo3/core/event/regular-event.js';
import { MultiRecordSelectionAction } from '@typo3/backend/multi-record-selection-action.js';
import Modal from '@typo3/backend/modal.js';
import { SeverityEnum } from '@typo3/backend/enum/severity.js';

const submit = (url, fields, uids = []) => {
  const form = document.createElement('form');
  form.method = 'post';
  form.action = url;
  form.hidden = true;
  Object.entries(fields).forEach(([name, value]) => form.append(Object.assign(document.createElement('input'), { type: 'hidden', name, value })));
  uids.forEach((uid) => form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'uids[]', value: uid })));
  document.body.append(form);
  form.submit();
  form.remove();
};

const confirmDelete = (configuration, content, severity, onConfirm) => {
  const buttonClass = severity === SeverityEnum.error ? 'btn-danger' : 'btn-warning';
  const modal = Modal.confirm(configuration.title, content, severity, [
    { text: configuration.cancel, active: true, btnClass: 'btn-default', name: 'cancel' },
    { text: configuration.ok, btnClass: buttonClass, name: 'delete' },
  ]);
  modal.addEventListener('button.clicked', (clickEvent) => {
    if (clickEvent.target.getAttribute('name') === 'delete') {
      onConfirm();
    }
    modal.hideModal();
  });
};

const selectionFields = (configuration) => ({ id: configuration.id, form: configuration.form, returnPage: configuration.returnPage });

new RegularEvent('multiRecordSelection:action:siteforms-export', (event) => {
  event.preventDefault();
  const configuration = event.detail.configuration;
  const uids = MultiRecordSelectionAction.getEntityIdentifiers(event.detail);
  if (uids.length) {
    submit(configuration.url, selectionFields(configuration), uids);
  }
}).bindTo(document);

new RegularEvent('multiRecordSelection:action:siteforms-delete', (event) => {
  event.preventDefault();
  const configuration = event.detail.configuration;
  const uids = MultiRecordSelectionAction.getEntityIdentifiers(event.detail);
  if (uids.length) {
    confirmDelete(configuration, configuration.content.replace('%d', String(uids.length)), SeverityEnum.warning, () => {
      submit(configuration.url, selectionFields(configuration), uids);
    });
  }
}).bindTo(document);

new RegularEvent('click', (event, item) => {
  event.preventDefault();
  const configuration = JSON.parse(item.dataset.siteformsPurge);
  confirmDelete(configuration, configuration.content, SeverityEnum.error, () => {
    submit(configuration.url, { id: configuration.id, days: configuration.days });
  });
}).delegateTo(document, '[data-siteforms-purge]');
