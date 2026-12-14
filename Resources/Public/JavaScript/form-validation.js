/*
 * Client-side validation for EXT:form, provided by EXT:siteforms.
 * Behaviour and rule semantics are documented in the extension's README.md.
 */

const ARGUMENT_PLACEHOLDER = '{siteforms:value}';
const BAD_INPUT = Symbol('badInput');

const isNumeric = (value) => /^\s*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?\s*$/.test(value);

const patternCache = new Map();
const compilePattern = (source, flags) => {
  const key = `${flags}/${source}`;
  if (!patternCache.has(key)) {
    let pattern = null;
    for (const candidate of [`${flags}u`, flags]) {
      try {
        pattern = new RegExp(source, candidate);
        break;
      } catch {
        // next flag set
      }
    }
    patternCache.set(key, pattern);
  }
  return patternCache.get(key);
};

/** Each check returns true, false, or a string (invalid; the message argument). */
const checks = {
  required: (field) => !field.isEmpty(),
  email: (field, rule, value) => typeof value === 'string' && /^[^\s@]+@[^\s@]+$/.test(value),
  length: (field, rule, value) => {
    const text = String(value);
    const length = [...text].length + (field.isTextarea ? (text.match(/\n/g) || []).length : 0);
    return length >= rule.min && (rule.max === null || length <= rule.max);
  },
  number: (field, rule, value) => value !== BAD_INPUT && isNumeric(value),
  range: (field, rule, value) => value === BAD_INPUT || !isNumeric(value)
    || (Number(value) >= rule.min && Number(value) <= rule.max),
  integer: (field, rule, value) => value !== BAD_INPUT && /^\s*[+-]?(0|[1-9]\d*)\s*$/.test(value),
  float: (field, rule, value) => value !== BAD_INPUT && value.includes('.') && /^[0-9.e+-]+$/.test(value),
  alphanumeric: (field, rule, value) => /^[\p{L}\d]*$/u.test(value),
  text: (field, rule, value) => !/<(?!\s)|\0/.test(value),
  pattern: (field, rule, value) => {
    const pattern = compilePattern(rule.source, rule.flags);
    return pattern === null || pattern.test(value);
  },
  count: (field, rule, value) => value.length >= rule.min && value.length <= rule.max,
  minFileSize: (field, rule) => field.files().every((file) => file.size >= rule.bytes),
  maxFileSize: (field, rule) => field.files().every((file) => file.size <= rule.bytes),
  mimeType: (field, rule) => {
    const rejected = field.files().find((file) => file.type !== '' && !rule.allowed.includes(file.type));
    return rejected ? rejected.type : true;
  },
  minDate: (field, rule, value) => !/^\d{4}-\d{2}-\d{2}$/.test(value) || value >= rule.date,
  maxDate: (field, rule, value) => !/^\d{4}-\d{2}-\d{2}$/.test(value) || value <= rule.date,
};

class Field {
  constructor(wrapper, errorClass) {
    this.wrapper = wrapper;
    this.id = wrapper.dataset.siteformsField;
    this.label = wrapper.dataset.siteformsLabel || '';
    this.errorClass = errorClass;
    this.rules = Field.parseRules(wrapper.dataset.siteformsRules);
    this.controls = [...wrapper.querySelectorAll('input, select, textarea')].filter(
      (control) => control.type !== 'hidden' && !control.closest('.form-element-fileupload-remove'),
    );
    this.isTextarea = this.controls[0]?.tagName === 'TEXTAREA';
    this.isGroup = this.controls.length > 1 || wrapper.tagName === 'FIELDSET';
    this.dirty = false;
    this.messages = [];

    this.errorElement = document.getElementById(`${this.id}-errors`);
    if (!this.errorElement) {
      this.errorElement = document.createElement('span');
      this.errorElement.id = `${this.id}-errors`;
      this.errorElement.hidden = true;
      wrapper.append(this.errorElement);
    }
    this.errorElement.classList.add('siteforms-error');
    this.errorElement.removeAttribute('role');

    const serverMessages = this.errorElement.hidden ? [] : this.errorElement.innerText.split('\n');
    this.messages = serverMessages.map((message) => message.trim()).filter(Boolean);
  }

  static parseRules(json) {
    try {
      const rules = JSON.parse(json || '[]');
      return Array.isArray(rules) ? rules.filter((rule) => checks[rule.type] && rule.message) : [];
    } catch {
      return [];
    }
  }

  get firstControl() {
    return this.controls[0] || null;
  }

  get describedElements() {
    if (!this.isGroup) {
      return this.controls;
    }
    const group = document.getElementById(this.id);
    return [group && this.wrapper.contains(group) ? group : this.wrapper];
  }

  files() {
    return this.controls.flatMap((control) => (control.type === 'file' ? [...control.files] : []));
  }

  value() {
    const control = this.firstControl;
    if (!control) {
      return '';
    }
    if (control.type === 'file') {
      return this.files();
    }
    if (control.type === 'radio') {
      return this.controls.find((radio) => radio.checked)?.value ?? '';
    }
    if (control.type === 'checkbox') {
      const checked = this.controls.filter((checkbox) => checkbox.checked).map((checkbox) => checkbox.value);
      return this.isGroup ? checked : (checked[0] ?? '');
    }
    if (control.tagName === 'SELECT' && control.multiple) {
      return [...control.selectedOptions].map((option) => option.value);
    }
    if (control.validity?.badInput) {
      return BAD_INPUT;
    }
    return control.value;
  }

  isEmpty() {
    const value = this.value();
    if (Array.isArray(value) && this.firstControl?.type === 'file') {
      return value.length === 0 && !document.getElementById(`${this.id}-preview`);
    }
    return value === '' || (Array.isArray(value) && value.length === 0);
  }

  isRequired() {
    return this.rules.some((rule) => rule.type === 'required');
  }

  validate() {
    const empty = this.isEmpty();
    const value = this.value();
    const messages = [];
    for (const rule of this.rules) {
      if (empty && rule.type !== 'required') {
        continue;
      }
      if (value === BAD_INPUT && !['number', 'range', 'integer', 'float'].includes(rule.type)) {
        continue;
      }
      const result = checks[rule.type](this, rule, value);
      if (result !== true) {
        const argument = typeof result === 'string' ? result : '';
        messages.push(rule.message.replace(ARGUMENT_PLACEHOLDER, argument));
      }
    }
    this.messages = [...new Set(messages)];
    this.render();
    return this.messages.length === 0;
  }

  render() {
    const invalid = this.messages.length > 0;
    const errorId = this.errorElement.id;

    this.errorElement.replaceChildren(
      ...this.messages.flatMap((message, index) => (index ? [document.createElement('br'), message] : [message])),
    );
    this.errorElement.hidden = !invalid;

    if (this.errorClass) {
      this.wrapper.classList.toggle(this.errorClass, invalid);
      this.controls.forEach((control) => control.classList.toggle(this.errorClass, invalid));
    }
    this.controls.forEach((control) => {
      if (invalid) {
        control.setAttribute('aria-invalid', 'true');
      } else {
        control.removeAttribute('aria-invalid');
      }
    });
    this.describedElements.forEach((element) => {
      const ids = (element.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId);
      if (invalid) {
        ids.unshift(errorId);
      }
      if (ids.length) {
        element.setAttribute('aria-describedby', ids.join(' '));
      } else {
        element.removeAttribute('aria-describedby');
      }
    });
  }
}

class FormValidation {
  constructor(form, summary) {
    this.form = form;
    this.summary = summary;
    this.summaryTitle = summary.querySelector('.siteforms-error-summary-title');
    this.summaryList = summary.querySelector('.siteforms-error-summary-list');
    this.submitting = false;

    const errorClass = summary.dataset.errorClass || '';
    this.fields = [...form.querySelectorAll('[data-siteforms-field]')]
      .filter((wrapper) => wrapper.dataset.siteformsField)
      .map((wrapper) => new Field(wrapper, errorClass));

    form.noValidate = true;
    form.addEventListener('submit', (event) => this.onSubmit(event));
    form.addEventListener('input', (event) => this.onInput(event));
    form.addEventListener('change', (event) => this.onInput(event));
    form.addEventListener('focusout', (event) => this.onFocusOut(event));
    window.addEventListener('pageshow', () => this.resetSubmitting());

    const requiredNote = form.querySelector('.siteforms-required-note');
    if (requiredNote && this.fields.some((field) => field.isRequired())) {
      requiredNote.hidden = false;
    }

    this.fields.filter((field) => field.messages.length).forEach((field) => field.render());
    if (this.invalidFields().length) {
      this.renderSummary();
      // The browser scrolls to the form's #anchor after loading and would drop an earlier focus.
      const focusSummary = () => window.requestAnimationFrame(() => this.focusSummary());
      if (document.readyState === 'complete') {
        focusSummary();
      } else {
        window.addEventListener('load', focusSummary, { once: true });
      }
    }
  }

  fieldFor(target) {
    return this.fields.find((field) => field.controls.includes(target)) || null;
  }

  invalidFields() {
    return this.fields.filter((field) => field.messages.length > 0);
  }

  onInput(event) {
    const field = this.fieldFor(event.target);
    if (!field) {
      return;
    }
    field.dirty = true;
    if (field.messages.length) {
      field.validate();
      this.refreshSummary();
    }
  }

  onFocusOut(event) {
    const field = this.fieldFor(event.target);
    if (!field || !field.dirty) {
      return;
    }
    if (event.relatedTarget && field.controls.includes(event.relatedTarget)) {
      return;
    }
    field.validate();
    this.refreshSummary();
  }

  onSubmit(event) {
    if (this.submitting) {
      event.preventDefault();
      return;
    }
    const submitter = event.submitter;
    if (submitter && (submitter.formNoValidate || submitter.hasAttribute('formnovalidate'))) {
      this.markSubmitting(submitter);
      return;
    }
    const valid = this.fields.map((field) => field.validate()).every(Boolean);
    if (!valid) {
      event.preventDefault();
      this.renderSummary();
      this.focusSummary();
      return;
    }
    this.summary.hidden = true;
    this.markSubmitting(submitter);
  }

  markSubmitting(submitter) {
    this.submitting = true;
    // Disable after the browser has collected the form data: the button's own value
    // (__currentPage) must still be submitted.
    if (submitter) {
      window.setTimeout(() => {
        submitter.disabled = true;
      });
      this.submitter = submitter;
    }
  }

  resetSubmitting() {
    this.submitting = false;
    if (this.submitter) {
      this.submitter.disabled = false;
    }
  }

  focusSummary() {
    this.summary.scrollIntoView({ block: 'center' });
    this.summary.focus({ preventScroll: true });
  }

  refreshSummary() {
    if (!this.summary.hidden) {
      this.renderSummary();
    }
  }

  renderSummary() {
    const invalid = this.invalidFields();
    if (!invalid.length) {
      this.summary.hidden = true;
      return;
    }
    const { titleOne = '', titleOther = '' } = this.summary.dataset;
    this.summaryTitle.textContent = invalid.length === 1
      ? titleOne
      : titleOther.replace('{count}', String(invalid.length));

    this.summaryList.replaceChildren(...invalid.map((field) => {
      const item = document.createElement('li');
      const link = document.createElement('a');
      const target = field.firstControl;
      link.href = `#${target?.id || field.id}`;
      link.textContent = field.label ? `${field.label}: ${field.messages.join(' ')}` : field.messages.join(' ');
      link.addEventListener('click', (event) => {
        if (!target) {
          return;
        }
        event.preventDefault();
        field.wrapper.scrollIntoView({ block: 'center' });
        target.focus({ preventScroll: true });
      });
      item.append(link);
      return item;
    }));
    this.summary.hidden = false;
  }
}

document.querySelectorAll('[data-siteforms-summary]').forEach((summary) => {
  const form = summary.closest('form');
  if (form && !form.dataset.siteformsEnhanced) {
    form.dataset.siteformsEnhanced = '1';
    new FormValidation(form, summary);
  }
});
