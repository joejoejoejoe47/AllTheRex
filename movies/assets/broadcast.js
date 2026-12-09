import { createBoard } from './board.js?v=1';

const root = document.querySelector('[data-broadcast]');
const seedNode = document.getElementById('board-seed');
let seed = {};
try {
  seed = JSON.parse(seedNode ? seedNode.textContent || '{}' : '{}');
} catch (_err) {
  seed = {};
}

const canvas = document.getElementById('board');
let board = null;
if (canvas) {
  try {
    board = createBoard(canvas, seed);
  } catch (err) {
    const caption = document.getElementById('board-caption');
    if (caption) caption.textContent = 'The 3D board could not start in this browser.';
  }
}

function text(id, value) {
  const node = document.getElementById(id);
  if (node && value != null) node.textContent = value;
}

function paint(state) {
  if (!state) return;
  text('bug-label', state.label || 'Standby');
  text('bug-detail', state.detail || '');
  const white = document.querySelector('#name-white strong');
  const black = document.querySelector('#name-black strong');
  if (white) white.textContent = state.white || 'Open seat';
  if (black) black.textContent = state.black || 'Open seat';
  const caption = document.getElementById('board-caption');
  if (caption) caption.textContent = (state.name || 'Game') + ' · ' + (state.detail || '');
  if (board) board.setState(state);
}

const boardUrl = root ? root.getAttribute('data-board-url') : '';
if (boardUrl) {
  const pull = function () {
    fetch(boardUrl, { headers: { Accept: 'application/json' } })
      .then((res) => (res.ok ? res.json() : null))
      .then((state) => { if (state && state.ok !== false) paint(state); })
      .catch(() => {});
  };
  window.setInterval(pull, 4000);
}

const segments = Array.prototype.map.call(document.querySelectorAll('.wheel li'), (li) => li.textContent.trim());
const wheel = document.getElementById('wheel');
const result = document.getElementById('wheel-result');
const form = document.getElementById('wheel-form');
let turn = Number(String(getComputedStyle(wheel || document.body).getPropertyValue('--turn')).replace('deg', '')) || 0;

function spinTo(index) {
  if (!wheel || !segments.length) return;
  const extra = (4 + Math.floor(Math.random() * 2)) * 360;
  const dest = turn - (turn % 360) - (index * 60) + extra;
  turn = dest;
  wheel.style.setProperty('--turn', dest + 'deg');
  if (result) result.textContent = segments[index];
}

if (form && wheel) {
  form.addEventListener('submit', function (event) {
    event.preventDefault();
    const index = Math.floor(Math.random() * segments.length);
    spinTo(index);
  });
}

const cueUrl = root ? root.getAttribute('data-cue-url') : '';
const line = document.getElementById('nar-line');
const speakBox = document.getElementById('speak-here');
let lastCue = line ? line.textContent : '';
let cueReady = false;

function speak(text) {
  if (!speakBox || !speakBox.checked) return;
  if (!window.speechSynthesis || !text) return;
  window.speechSynthesis.cancel();
  const utter = new SpeechSynthesisUtterance(text);
  utter.lang = 'en-US';
  window.speechSynthesis.speak(utter);
}

if (cueUrl && line) {
  window.setInterval(function () {
    fetch(cueUrl, { headers: { Accept: 'application/json' } })
      .then((res) => (res.ok ? res.json() : null))
      .then((cue) => {
        if (!cue) return;
        const name = document.getElementById('nar-name');
        const role = document.getElementById('nar-role');
        if (name && cue.name) name.textContent = cue.name;
        if (role && cue.role) role.textContent = cue.role;
        const next = cue.text || 'The booth is quiet.';
        if (cueReady && next !== lastCue && cue.text) speak(next);
        lastCue = next;
        line.textContent = next;
        cueReady = true;
      })
      .catch(() => {});
  }, 3000);
}

const cueForm = document.querySelector('.cue-form');
if (cueForm && cueUrl) {
  cueForm.addEventListener('submit', function (event) {
    const field = cueForm.querySelector('input[name="text"]');
    const token = document.querySelector('meta[name="csrf"]');
    if (!field || !field.value.trim() || !token) return;
    event.preventDefault();
    fetch(cueUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-Token': token.getAttribute('content') || '',
      },
      body: JSON.stringify({ text: field.value.trim() }),
    })
      .then((res) => (res.ok ? res.json() : null))
      .then((payload) => {
        if (payload && payload.cue && line) {
          line.textContent = payload.cue.text;
          lastCue = payload.cue.text;
          speak(payload.cue.text);
          field.value = '';
        }
      })
      .catch(() => { cueForm.submit(); });
  });
}
