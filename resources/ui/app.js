import { ask, h, icon, list } from './lib.js';
import { openCell, openKey, openNew } from './panel.js';

const main = document.getElementById('main');
const search = document.getElementById('search');
const picker = document.getElementById('picker');
const missingOnly = document.getElementById('missing');

let project = null;
let refreshes = 0;

const LABELS = { set: 'Set', missing: 'Missing', unset: 'Not set', locked: 'Locked' };
const ICONS = { set: 'check', inherited: 'arrow-turn-down-right', missing: 'exclamation-circle', locked: 'lock-closed' };

/** Reads everything again. Gives back the project, or null if that didn't work. */
async function refresh() {
  const turn = ++refreshes;

  main.setAttribute('aria-busy', 'true');

  try {
    const latest = await ask('overview');

    // An answer that was overtaken by a newer one would bring back old states.
    if (turn === refreshes) {
      project = latest;
      show();
    }

    return latest;
  } catch (problem) {
    document.getElementById('tools').hidden = true;
    main.replaceChildren(h('p', { class: 'empty', role: 'alert' }, problem.message));

    return null;
  } finally {
    main.removeAttribute('aria-busy');
  }
}

function show() {
  const names = project.environments.map((environment) => environment.name);
  const missing = project.keys.filter((key) => Object.values(key.states).includes('missing')).length;
  const chosen = names.includes(picker.value) ? picker.value : names[0];

  document.title = `${project.app} secrets`;
  document.getElementById('app').textContent = project.app;
  document.getElementById('tools').hidden = false;

  picker.replaceChildren(...names.map((name) => h('option', { value: name }, name)));
  picker.value = chosen;

  document.getElementById('missing-label').textContent = `Missing (${missing})`;
  document.getElementById('missing-filter').hidden = missing === 0 && !missingOnly.checked;

  drawTable();
}

function drawTable() {
  const wanted = search.value.trim().toLowerCase();
  const keys = project.keys.filter((key) => key.name.toLowerCase().includes(wanted)
    && (!missingOnly.checked || Object.values(key.states).includes('missing')));

  // Changing the table must not lose someone's place in it.
  const place = document.activeElement?.closest('[data-place]')?.dataset.place;

  main.replaceChildren(
    ...lockedNotices(),
    keys.length === 0 ? empty(wanted) : table(keys),
  );

  if (place) {
    main.querySelector(`[data-place="${CSS.escape(place)}"]`)?.focus();
  }
}

/** One line for each reason, since environments often share one. */
function lockedNotices() {
  const locked = project.environments.filter((environment) => environment.locked);

  return [...new Set(locked.map((environment) => environment.locked))].map((reason) => {
    const names = locked.filter((environment) => environment.locked === reason).map((environment) => environment.name);

    return h('p', { class: 'notice' }, icon('lock-closed'),
      h('span', {}, h('strong', {}, list.format(names)), ` ${names.length === 1 ? 'is' : 'are'} locked. ${reason}`));
  });
}

function empty(wanted) {
  if (project.keys.length === 0) {
    return h('div', { class: 'empty' },
      h('p', {}, 'There are no keys yet.'),
      h('p', { class: 'quiet' }, 'Add the first one here, or bring in a whole file with ', h('code', {}, 'keep import .env --env=local'), '.'));
  }

  return h('p', { class: 'empty' }, wanted ? `No keys match “${search.value.trim()}”.` : 'Nothing is missing.');
}

function table(keys) {
  return h('div', { class: 'scroll' }, h('table', { onkeydown: moveFocus },
    h('thead', {}, h('tr', {},
      h('th', { scope: 'col' }, 'Key'),
      project.environments.map((environment) => h('th', { scope: 'col', 'data-shown': shown(environment.name) },
        h('span', { class: 'environment' }, environment.name, environment.protected && [icon('shield-check'), h('span', { class: 'sr-only' }, ' (protected)')]),
        h('span', { class: 'quiet' }, about(environment)))),
    )),
    h('tbody', {}, keys.map(row)),
  ));
}

function about(environment) {
  return [
    environment.parent && `Extends ${environment.parent}`,
    !environment.deployable && 'Shared values',
  ].filter(Boolean).join(', ') || (environment.protected ? 'Protected' : '\u00a0');
}

function row(key) {
  const tags = [!key.listed && 'not in keep.json', key.optional && 'optional', key.plain && 'not a secret'].filter(Boolean);

  return h('tr', {},
    h('th', { scope: 'row' }, h('button', { type: 'button', class: 'cell key', 'data-place': key.name, onclick: () => openKey(project, key, refresh) },
      h('span', { class: 'name' }, key.name),
      tags.length > 0 && h('span', { class: 'quiet' }, tags.join(', ')))),
    project.environments.map((environment) => {
      const state = key.states[environment.name];

      return h('td', { 'data-shown': shown(environment.name) }, h('button', {
        type: 'button',
        class: `cell ${state}`,
        'data-place': `${key.name} ${environment.name}`,
        'aria-label': `${key.name} in ${environment.name}: ${label(state, environment)}`,
        onclick: () => openCell(project, key, environment, refresh),
      }, ICONS[state] && icon(ICONS[state]), h('span', {}, label(state, environment))));
    }),
  );
}

function label(state, environment) {
  return state === 'inherited' ? `From ${environment.parent}` : LABELS[state];
}

/** On a phone the table shows one environment, the one in the picker. */
function shown(name) {
  return String(name === picker.value);
}

/** Lets the arrow keys walk the table. */
function moveFocus(event) {
  const step = { ArrowLeft: [0, -1], ArrowRight: [0, 1], ArrowUp: [-1, 0], ArrowDown: [1, 0] }[event.key];
  const cell = event.target.closest('th, td');

  if (!step || !cell) {
    return;
  }

  const rows = event.currentTarget.tBodies[0].rows;
  const row = rows[cell.parentElement.sectionRowIndex + step[0]];
  let next = row?.cells[cell.cellIndex + step[1]];

  // A phone shows one environment, so step over the others.
  while (next && !next.offsetParent) {
    next = row.cells[next.cellIndex + (step[1] || 1)];
  }

  if (next) {
    event.preventDefault();
    next.querySelector('button').focus();
  }
}

search.addEventListener('input', drawTable);
missingOnly.addEventListener('change', drawTable);
picker.addEventListener('change', drawTable);
document.getElementById('refresh').addEventListener('click', refresh);
document.getElementById('new').addEventListener('click', () => openNew(project, picker.value, refresh));

document.addEventListener('keydown', (event) => {
  if (event.key === '/' && !event.target.closest('input, textarea, select, dialog')) {
    event.preventDefault();
    search.focus();
  }
});

refresh();
