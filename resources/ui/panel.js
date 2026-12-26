import { ask, clearToast, h, icon, list as sentence, toast, when } from './lib.js';

const dialog = document.getElementById('panel');
const FIRST_VERSIONS = 5;

/** True while there is typed text that closing would lose. */
let unsaved = () => false;

/** What each sheet is still waiting for. */
const busy = new WeakMap();

dialog.addEventListener('close', () => {
  // This arrives late, when the next panel may already be open.
  if (!dialog.open) {
    empty();
  }
});

dialog.addEventListener('cancel', (event) => {
  event.preventDefault();
  leave();
});

dialog.addEventListener('mousedown', (event) => {
  if (event.target === dialog) {
    leave();
  }
});

/** Takes any value off the page as soon as it isn't needed. */
function empty() {
  dialog.replaceChildren();
  unsaved = () => false;
}

function close() {
  dialog.close();
  empty();
}

/** Closes the panel, but asks first if that would lose something. */
function leave() {
  // Wait for the answer, or nobody would see that a save went wrong.
  if (dialog.querySelector('.sheet[inert]')) {
    return;
  }

  if (!unsaved()) {
    close();

    return;
  }

  if (dialog.querySelector('.leaving')) {
    return;
  }

  const stay = h('button', { type: 'button', class: 'button small', onclick: () => question.remove() }, 'Keep editing');
  const question = h('div', { class: 'leaving', role: 'alertdialog', 'aria-labelledby': 'leaving' },
    h('p', { id: 'leaving' }, "You haven't saved what you typed."),
    h('div', { class: 'actions' }, stay, h('button', { type: 'button', class: 'button small danger', onclick: close }, 'Close without saving')));

  dialog.append(question);
  stay.focus();
}

/** Shows a panel in place of any other. Gives back its sheet, which later tells whether it's still the one on show. */
function open(title, subtitle, ...content) {
  const sheet = h('div', { class: 'sheet' },
    h('header', { class: 'sheet-head' },
      h('div', {}, h('h2', { id: 'panel-title', class: subtitle ? 'mono' : null }, title), subtitle && h('p', { class: 'quiet' }, subtitle)),
      h('button', { type: 'button', class: 'button icon-only ghost', 'aria-label': 'Close', onclick: leave }, icon('x-mark'))),
    ...content);

  clearToast();
  empty();
  dialog.append(sheet);
  dialog.setAttribute('aria-labelledby', 'panel-title');

  if (!dialog.open) {
    dialog.showModal();
  }

  return sheet;
}

/** Opens the same key again, as it is now. Does nothing if someone closed the sheet or opened another meanwhile. */
async function reopen(sheet, refresh, name, show) {
  const project = await refresh();

  if (!sheet.isConnected) {
    return;
  }

  if (!project) {
    throw new Error(`Keep couldn't open ${name} again.`);
  }

  const key = project.keys.find((key) => key.name === name);

  if (key) {
    await show(project, key);
  } else {
    close();
    toast(`${name} is gone.`, { failed: true });
  }
}

/** One key in one environment. */
export async function openCell(project, key, environment, refresh) {
  const { name } = environment;
  const about = { key: key.name, environment: name };
  const place = h('span', {}, `In ${name}`);
  const waiting = h('div', { role: 'status' }, h('p', { class: 'quiet' }, 'Opening…'));
  const early = open(key.name, place, waiting);
  let opened;

  // Nobody can type until this arrives. A change before then would otherwise look like something they had seen.
  try {
    opened = await ask('open', about);
  } catch (refusal) {
    const failed = problemBox();
    waiting.replaceWith(failed.element);
    failed.show(refusal.message);

    return;
  }

  if (early.isConnected) {
    showCell(project, key, environment, refresh, opened);
  }
}

function showCell(project, key, environment, refresh, { state, was, plain, held, versions, delete_warning: warning }) {
  const { name } = environment;
  const about = { key: key.name, environment: name };
  const hasValue = state === 'set' || state === 'inherited';
  const problem = problemBox();
  const protection = protectedField(environment, 'see or change it');
  const editor = valueEditor(hasValue ? 'Hidden. Type here to replace it.' : 'Type or paste a value');
  const history = h('section', { class: 'part' });
  const saveButton = h('button', { type: 'submit', class: 'button primary' }, 'Save');
  const eye = h('button', { type: 'button', class: 'button small with-icon', onclick: () => attempt(reveal) }, icon('eye'), 'Reveal');
  const copy = h('button', { type: 'button', class: 'button small with-icon', onclick: () => attempt(copyValue) }, icon('clipboard-document'), h('span', { 'aria-live': 'polite' }, 'Copy'));
  const remove = h('div', { class: 'part' });
  const conflict = h('div', { class: 'contents' });

  const attempt = (work) => run(work, { sheet, problem, protection });

  /** Changes something. If someone else did so first, offers to do it anyway after showing their value. */
  const change = (work, anyway) => run(work, {
    sheet,
    problem,
    protection,
    saving: true,
    offers: { changed: h('button', { type: 'button', class: 'button small', onclick: () => attempt(() => compare(work, anyway)) }, 'Show what changed') },
  });

  const form = h('form', { class: 'stack', onsubmit: (event) => { event.preventDefault(); change(save, 'Save mine instead'); } },
    protection.element,
    h('div', { class: 'field' },
      h('div', { class: 'field-head' },
        h('label', { for: 'value' }, 'Value'),
        hasValue && h('div', { class: 'actions' }, eye, copy)),
      editor.element,
      state === 'inherited' && h('p', { class: 'quiet' }, `This comes from ${environment.parent}. Save a value here to give ${name} its own.`),
      state === 'locked' && h('p', { class: 'quiet' }, `${environment.parent} is locked, so Keep can't tell whether this key has a value there. Save one here to give ${name} its own.`),
      plain && h('p', { class: 'quiet' }, "This isn't a secret, so commands show it without being asked."),
      usedBy(project, key, environment)),
    problem.element,
    conflict,
    h('div', { class: 'actions' }, saveButton));

  const sheet = open(key.name, h('span', {}, `In ${name}`), form, history, remove);

  unsaved = editor.changed;
  (environment.protected ? protection.input : editor.input).focus();
  showHistory();
  showRemove();

  /** Shows the value someone else saved, apart from anything typed here, and lets the person choose. */
  async function compare(work, anyway) {
    // In this order, a save in between shows up as another change.
    const now = await ask('open', about);
    const shown = now.plain && !plain;
    const moved = now.was !== was || !shown;
    const found = moved && (now.state === 'set' || now.state === 'inherited');
    const theirs = found ? (await ask('reveal', { ...about, ...protection.fields() })).value : null;
    const says = {
      set: 'The value is now:',
      inherited: `The value now comes from ${environment.parent}:`,
      locked: `${environment.parent} is locked now, so Keep can't tell whether this key has a value there.`,
      none: 'There is no value any more.',
    }[now.state];
    const keep = h('button', { type: 'button', class: 'button small', onclick: () => run(() => reopen(sheet, refresh, key.name, (project, key) => openCell(project, key, project.environments.find((now) => now.name === name) ?? environment, refresh)), { sheet, problem, saving: true }) }, !moved || now.state === 'locked' ? "Don't save mine" : 'Keep theirs');

    conflict.replaceChildren(h('div', { class: 'field', role: 'group', 'aria-labelledby': 'theirs' },
      h('p', { id: 'theirs' }, [moved && says, shown && "This key isn't a secret any more, so commands will show what you save."].filter(Boolean).join(' ')),
      found && valueBox(theirs),
      h('div', { class: 'actions' }, keep, h('button', {
        type: 'button',
        class: 'button small danger',
        onclick: () => {
          ({ was, plain } = now);
          conflict.replaceChildren();
          saveButton.hidden = false;
          change(work, anyway);
        },
      }, anyway))));
    saveButton.hidden = true;
    keep.focus();
  }

  async function reveal() {
    if (editor.changed()) {
      throw new Error('Clear what you typed first, because the saved value would replace it.');
    }

    const { value } = await ask('reveal', { ...about, ...protection.fields() });

    if (editor.changed()) {
      throw new Error('You typed something in the meantime, so the saved value stays hidden.');
    }

    editor.show(value);
    eye.hidden = true;
  }

  async function copyValue() {
    await copyText(async () => (await ask('reveal', { ...about, ...protection.fields() })).value);
    copy.lastChild.textContent = 'Copied';
    setTimeout(() => { copy.lastChild.textContent = 'Copy'; }, 2000);
  }

  async function save() {
    const answer = await ask('set', { ...about, ...editor.fields(), ...protection.fields(), was, plain });
    finish(`Saved ${key.name} in ${name}.`, answer);
  }

  /** Restoring and deleting close the panel, so they would lose it. */
  function ensureNothingTyped() {
    if (editor.changed()) {
      throw new Error('Save or clear what you typed first, because this would lose it.');
    }
  }

  async function restore({ id: version, mark }) {
    ensureNothingTyped();
    const answer = await ask('restore', { ...about, ...protection.fields(), version, mark, was, plain });
    finish(`Restored ${key.name} in ${name}.`, answer);
  }

  async function erase() {
    ensureNothingTyped();
    const answer = await ask('delete', { ...about, ...protection.fields(), was });
    finish(`Deleted ${key.name} from ${name}.`, answer);
  }

  function finish(message, answer) {
    if (sheet.isConnected) {
      close();
    }

    announce(project, message, answer);
    refresh();
  }

  function showHistory() {
    const shown = versions.slice(0, FIRST_VERSIONS);
    const rest = versions.slice(FIRST_VERSIONS);
    const list = h('ol', { role: 'list', class: 'versions' }, shown.map((version, index) => versionRow(version, held && index === 0)));

    history.replaceChildren(...(versions.length === 0 ? [] : [
      h('h3', {}, 'History'),
      list,
      rest.length > 0 && h('button', {
        type: 'button',
        class: 'button small',
        onclick: (event) => { list.append(...rest.map((version) => versionRow(version, false))); event.target.remove(); },
      }, `Show ${rest.length} more`),
    ].filter(Boolean)));
  }

  function versionRow(version, current) {
    const value = h('div', {});
    const show = h('button', { type: 'button', class: 'button small', 'aria-label': `Reveal version ${version.id}`, 'aria-expanded': 'false', onclick: () => attempt(toggle) }, 'Reveal');

    async function toggle() {
      if (value.hasChildNodes()) {
        value.replaceChildren();
        label('Reveal', false);

        return;
      }

      const revealed = await ask('reveal', { ...about, ...protection.fields(), version: version.id });
      value.replaceChildren(valueBox(revealed.value));
      label('Hide', true);
    }

    function label(verb, expanded) {
      show.textContent = verb;
      show.setAttribute('aria-label', `${verb} version ${version.id}`);
      show.setAttribute('aria-expanded', expanded);
    }

    return h('li', {},
      h('div', { class: 'version' },
        h('div', {},
          h('p', {}, version.changed_at ? when(version.changed_at) : `Version ${version.id}`, current && h('span', { class: 'quiet' }, ' (current)')),
          version.changed_by && h('p', { class: 'quiet' }, version.changed_by)),
        version.readable
          ? !current && h('div', { class: 'actions' }, show, h('button', { type: 'button', class: 'button small', 'aria-label': `Restore version ${version.id}`, onclick: () => change(() => restore(version), 'Restore it anyway') }, 'Restore'))
          : h('p', { class: 'quiet' }, "Can't open")),
      value);
  }

  function showRemove() {
    const start = h('button', { type: 'button', class: 'button small with-icon danger', onclick: () => remove.replaceChildren(sure) }, icon('trash'), 'Delete this value');
    const sure = h('div', { class: 'stack' },
      h('p', {}, `Delete ${key.name} from ${name}? ${warning}`),
      h('div', { class: 'actions' },
        h('button', { type: 'button', class: 'button small danger', onclick: () => change(erase, 'Delete it anyway') }, 'Delete it'),
        h('button', { type: 'button', class: 'button small', onclick: () => remove.replaceChildren(start) }, 'Keep it')));

    remove.replaceChildren(...(held ? [start] : []));
  }
}

/** A key that isn't in the table yet. */
export function openNew(project, chosen, refresh) {
  const problem = problemBox();
  const editor = valueEditor('Type or paste a value');
  const name = h('input', { type: 'text', id: 'name', name: 'name', class: 'mono', required: true, placeholder: 'STRIPE_SECRET', autocomplete: 'off', autocapitalize: 'characters', spellcheck: 'false' });
  const picker = h('select', { id: 'environment', name: 'environment', onchange: guard }, project.environments.map((environment) => h('option', { value: environment.name, disabled: environment.locked !== null }, environment.name)));
  const plain = checkbox('plain', "It isn't a secret", 'Commands show it without being asked, such as a URL.');
  const optional = checkbox('optional', "It's optional", "A missing value doesn't stop a deploy.");
  const guarded = h('div', { class: 'contents' });
  let protection = protectedField({ protected: false });

  // Start on one this login can open.
  picker.value = project.environments.find((environment) => environment.name === chosen && !environment.locked)?.name
    ?? project.environments.find((environment) => !environment.locked)?.name ?? '';

  const sheet = open('Add a key', null, h('form', { class: 'stack', onsubmit: (event) => { event.preventDefault(); add('none'); } },
    h('div', { class: 'field' }, h('label', { for: 'name' }, 'Name'), name),
    h('div', { class: 'field' }, h('label', { for: 'environment' }, 'Environment'), h('div', { class: 'picker always' }, picker, icon('chevron-down'))),
    guarded,
    h('div', { class: 'field' }, h('div', { class: 'field-head' }, h('label', { for: 'value' }, 'Value')), editor.element),
    plain.element,
    optional.element,
    problem.element,
    h('div', { class: 'actions' }, h('button', { type: 'submit', class: 'button primary' }, 'Add key'))));

  unsaved = editor.changed;
  guard();
  name.focus();

  function guard() {
    protection = protectedField(project.environments.find((environment) => environment.name === picker.value) ?? { protected: false }, 'add a key to it');
    guarded.replaceChildren(protection.element);
  }

  function add(was) {
    const anyway = h('button', { type: 'button', class: 'button small danger', onclick: () => add('locked') }, 'Add it anyway');

    run(() => save(was), { sheet, problem, protection, offers: { locked: anyway }, saving: true });
  }

  async function save(was) {
    const key = name.value.trim();

    if (project.keys.some((existing) => existing.name === key)) {
      throw new Error(`${key} is already in the table. Choose it there to change it.`);
    }

    const answer = await ask('set', {
      key,
      environment: picker.value,
      ...editor.fields(),
      ...protection.fields(),
      was,
      rule: { plain: plain.input.checked, optional: optional.input.checked, only: [] },
    }).catch((refusal) => {
      // Someone else added it, so bring it into the table.
      refusal.reason === 'changed' && refresh();

      throw refusal;
    });

    close();
    announce(project, `Added ${key} to ${picker.value}.`, answer);
    refresh();
  }
}

/** What keep.json says about a key, and deleting it everywhere. */
export function openKey(project, key, refresh) {
  const problem = problemBox();
  const plain = checkbox('plain', "It isn't a secret", 'Commands show it without being asked, such as a URL.', key.plain);
  const optional = checkbox('optional', "It's optional", "A missing value doesn't stop a deploy.", key.optional);
  const only = project.environments.map((environment) => checkbox(`only-${environment.name}`, environment.name, null, key.only.includes(environment.name)));
  const typed = h('input', { type: 'text', id: 'everywhere', name: 'everywhere', class: 'mono', autocomplete: 'off', spellcheck: 'false' });
  const forgetProblem = problemBox();
  const remove = h('div', { class: 'part' });
  const start = h('button', { type: 'button', class: 'button small with-icon danger', onclick: () => run(confirm, { sheet, problem: forgetProblem }) }, icon('trash'), 'Delete it everywhere');
  const sure = h('form', { class: 'stack', onsubmit: (event) => { event.preventDefault(); run(forget, { sheet, problem: forgetProblem, offers: { changed: again('Start again') }, saving: true }); } },
    h('div', { class: 'field' },
      h('label', { for: 'everywhere' }, `This deletes ${key.name} from every environment and from keep.json. Type its name to continue.`),
      typed),
    h('div', { class: 'actions' },
      h('button', { type: 'submit', class: 'button small danger' }, 'Delete it everywhere'),
      h('button', { type: 'button', class: 'button small', onclick: () => remove.replaceChildren(start) }, 'Keep it')));

  const again = (label) => h('button', { type: 'button', class: 'button small', onclick: () => run(() => reopen(sheet, refresh, key.name, (project, key) => openKey(project, key, refresh)), { sheet, problem, saving: true }) }, label);
  let holders;
  const sheet = open(key.name, key.listed ? 'In every environment' : "keep.json doesn't list this key. Save to add it.",
    h('form', { class: 'stack', onsubmit: (event) => { event.preventDefault(); run(save, { sheet, problem, offers: { changed: again('Show the new settings') }, saving: true }); } },
      plain.element,
      optional.element,
      h('fieldset', {},
        h('legend', {}, 'Only needed in'),
        h('p', { class: 'quiet' }, 'Leave these empty if every environment needs it.'),
        only.map((box) => box.element)),
      problem.element,
      h('div', { class: 'actions' }, h('button', { type: 'submit', class: 'button primary' }, 'Save'))),
    remove,
    forgetProblem.element);
  remove.replaceChildren(start);

  /** Remembers what there is to delete, so that nothing newer gets deleted too. */
  async function confirm() {
    holders = (await ask('holders', { key: key.name })).was;
    remove.replaceChildren(sure);
    typed.focus();
  }

  async function save() {
    const answer = await ask('rule', {
      key: key.name,
      plain: plain.input.checked,
      optional: optional.input.checked,
      only: project.environments.filter((_, index) => only[index].input.checked).map((environment) => environment.name),
      was: key.listed ? { plain: key.plain, optional: key.optional, only: key.only } : null,
    });

    close();
    announce(project, `Saved ${key.name}.`, answer);
    refresh();
  }

  async function forget() {
    const answer = await ask('forget', { key: key.name, confirm: typed.value, was: holders });

    close();
    announce(project, answer.locked.length === 0
      ? `Deleted ${key.name} everywhere.`
      : `Deleted ${key.name}, except from ${sentence.format(answer.locked)}, which you can't open.`, answer);
    refresh();
  }
}

/**
 * Does one thing at a time in a sheet, and shows why if it doesn't work.
 *
 * @param saving  nothing in the sheet can change until there is an answer
 * @param offers  a button for each reason it can be refused for that has a next step
 */
async function run(work, { sheet, problem, protection = null, offers = {}, saving = false }) {
  const focused = document.activeElement;
  const earlier = busy.get(sheet);

  if (earlier) {
    // A second click does nothing. But a change waits for a value that is still loading, so a click on Save always counts.
    if (!saving || sheet.inert) {
      return;
    }

    sheet.inert = true;
  }

  if (saving) {
    // Closing without saving isn't a choice any more.
    dialog.querySelector('.leaving')?.remove();
  }

  if (earlier) {
    await earlier;

    // Browsers can close a panel without asking.
    if (!sheet.isConnected) {
      toast('The panel closed before Keep could start. Nothing was changed.', { stay: true, failed: true });

      return;
    }
  }

  let refusal = null;
  let done;

  problem.hide();
  busy.set(sheet, new Promise((resolve) => { done = resolve; }));
  sheet.inert = saving;

  try {
    await work();
  } catch (error) {
    refusal = error;
  }

  busy.delete(sheet);
  sheet.inert = false;
  done();

  if (refusal === null) {
    return;
  }

  // Browsers can close a panel without asking.
  if (saving && !sheet.isConnected) {
    toast(refusal.message, { stay: true, failed: true });

    return;
  }

  problem.show(refusal.message, offers[refusal.reason]);

  if (refusal.reason === 'confirm' && protection) {
    protection.ask();
  } else if (saving) {
    focused.focus();
  }
}

function announce(project, message, answer) {
  const commit = project.store === 'sops' ? 'Commit the change to keep.json and .keep to share it.' : 'Commit the change to keep.json.';
  const notes = [answer.note, (answer.project_changed || project.store === 'sops') && commit].filter(Boolean);

  toast(message, { note: notes.join(' ') || null, stay: notes.length > 0 });
}

function valueBox(value) {
  return h('pre', { class: 'value', translate: 'no' }, value === '' ? '(blank)' : value);
}

function problemBox() {
  const element = h('div', { class: 'problem', role: 'alert', hidden: true });

  return {
    element,
    show(message, action = null) {
      element.replaceChildren(h('p', {}, message), ...(action ? [action] : []));
      element.hidden = false;
    },
    hide() {
      element.hidden = true;
    },
  };
}

/** Asks for the name of a protected environment. The server checks it, and may ask after someone just protected it. */
function protectedField(environment, action = '') {
  const input = h('input', { type: 'text', id: 'confirm', name: 'confirm', autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false' });
  const element = h('div', { class: 'field guard', hidden: !environment.protected },
    h('label', { for: 'confirm' }, icon('shield-check'), h('span', {}, `${environment.name} is protected. Type its name to ${action}.`)),
    input);

  return {
    element,
    input,
    ask() {
      element.hidden = false;
      input.focus();
    },
    fields: () => ({ confirm: input.value.trim() }),
  };
}

/** Other environments that take this value from here. */
function usedBy(project, key, environment) {
  const names = project.environments.filter((other) => other.parent === environment.name && ['inherited', 'missing', 'unset'].includes(key.states[other.name])).map((other) => other.name);

  return names.length > 0 && h('p', { class: 'quiet' }, `${sentence.format(names)} ${names.length === 1 ? 'uses' : 'use'} this value too.`);
}

function valueEditor(placeholder) {
  const input = h('textarea', {
    id: 'value', name: 'value', rows: 3, class: 'mono', placeholder, autocomplete: 'off', autocapitalize: 'none', autocorrect: 'off',
    // Some browsers send what you type to a spelling or writing service.
    spellcheck: 'false', writingsuggestions: 'false', translate: 'no', 'data-1p-ignore': true, 'data-lpignore': 'true',
    oninput: update,
    onkeydown: (event) => {
      if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        input.form.requestSubmit();
      }
    },
  });
  const blank = checkbox('blank', 'Save it blank', null);
  const hint = h('p', { class: 'quiet', hidden: true });
  let saved = '';
  let revealed = false;
  let windows = false;

  blank.element.hidden = true;

  function changed() {
    return input.value !== saved || blank.input.checked;
  }

  /** Offers a blank value only when the box is empty, and points out spaces nobody can see. */
  function update() {
    blank.element.hidden = input.value !== '';
    blank.input.checked &&= input.value === '';
    hint.hidden = input.value === '' || input.value === input.value.trim();
    hint.textContent = 'This value starts or ends with a space or a line break. It is saved exactly as you see it.';
  }

  update();

  return {
    input,
    element: h('div', { class: 'stack tight' }, input, hint, blank.element),
    changed,
    show(value) {
      // A text box turns every kind of line break into \n, so remember which kind this value uses. It can't keep a mix.
      windows = value.includes('\r\n') && !/(^|[^\r])\n/.test(value);
      saved = windows ? value.replaceAll('\r\n', '\n') : value;
      input.value = saved;
      revealed = true;
      update();
      input.placeholder = '(blank)';

      if (input.value !== saved) {
        input.readOnly = true;
        hint.hidden = false;
        hint.textContent = "This value holds line breaks that a browser can't edit. Change it with keep set.";
      }
    },
    fields() {
      if (input.readOnly) {
        throw new Error("A browser can't edit this value without changing its line breaks. Use keep set.");
      }

      if (!changed()) {
        throw new Error(revealed ? "You haven't changed the value." : 'Type a value first, or choose to save it blank.');
      }

      return { value: windows ? input.value.replaceAll('\n', '\r\n') : input.value, blank: blank.input.checked };
    },
  };
}

function checkbox(id, label, help, checked = false) {
  const input = h('input', { type: 'checkbox', id, name: id, checked });

  return {
    input,
    element: h('div', { class: 'check' }, input, h('div', {}, h('label', { for: id }, label), help && h('p', { class: 'quiet' }, help))),
  };
}

/** Safari only allows copying if the text is promised during the click. */
async function copyText(read) {
  let failure = null;
  const text = read().catch((refusal) => { failure = refusal; throw refusal; });

  try {
    await navigator.clipboard.write([new ClipboardItem({ 'text/plain': text.then((value) => new Blob([value], { type: 'text/plain' })) })]);
  } catch (error) {
    throw failure ?? new Error("The browser didn't allow copying. Choose Reveal and copy it yourself.", { cause: error });
  }
}
