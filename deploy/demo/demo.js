'use strict';
const $ = (id) => document.getElementById(id);
let token = '';
let busy = false;
let graph = null;
let current = null;
const controls = ['start', 'status', 'resume', 'destroy'];

function notice(message) { $('notice').textContent = message; }
function element(tag, value, className) {
  const node = document.createElement(tag);
  node.textContent = value;
  if (className) node.className = className;
  return node;
}
function updateControls() {
  $('connect').disabled = busy || Boolean(token);
  $('disconnect').disabled = busy || !token;
  $('token').disabled = Boolean(token) || busy;
  $('graph').disabled = Boolean(token) || busy;
  $('session').disabled = busy || !token;
  controls.forEach((id) => { $(id).disabled = busy || !token || (id !== 'start' && !$('session').value.trim()); });
  $('node').querySelectorAll('button').forEach((button) => { button.disabled = busy || !token || button.dataset.unavailable === 'true'; });
}
async function api(method, path, body) {
  const options = { method, headers: { Authorization: 'Bearer ' + token, Accept: 'application/json' }, cache: 'no-store' };
  if (body !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(body);
  }
  const response = await fetch(path, options);
  const data = await response.json();
  $('response').textContent = JSON.stringify(data, null, 2);
  if (!response.ok) {
    throw new Error((data.error?.code ?? response.status) + ' · ' + (data.error?.message ?? 'HTTP error'));
  }
  return data;
}
async function run(action) {
  if (busy) return;
  busy = true;
  updateControls();
  try { await action(); }
  catch (error) { notice(error.message || 'Connection error'); }
  finally { busy = false; updateControls(); }
}
function drawGraph() {
  const view = $('graph-view');
  view.replaceChildren();
  if (!graph) { view.append(element('p', 'No graph loaded.', 'muted')); return; }
  const nodes = graph.nodes || [];
  const edges = graph.edges || [];
  $('counts').textContent = nodes.length + ' nodes · ' + edges.length + ' edges';
  for (const node of nodes) {
    const row = element('div', '', 'graph-row' + (node.id === current ? ' current' : ''));
    row.append(element('span', 'Node ' + node.id + (node.isTerminal ? ' · Terminal' : '')));
    const outgoing = edges.filter((edge) => edge.fromNode === node.id);
    row.append(element('span', outgoing.map((edge) => '→ ' + edge.toNode + ' (#' + edge.id + ')').join(' · ') || '—', 'muted'));
    view.append(row);
  }
}
function renderSession(data) {
  if (data.session_id) $('session').value = data.session_id;
  const state = data.state || {};
  const payload = data.payload || {};
  current = state.current_node ?? state.node_id ?? payload.node_id ?? null;
  const view = $('node');
  view.replaceChildren();
  view.append(element('h3', payload.title || ('Node ' + (current ?? '—'))));
  if (payload.subtitle) view.append(element('p', payload.subtitle, 'muted'));
  if (payload.description) view.append(element('p', payload.description));
  const terminal = payload.type === 'terminal' || payload.is_terminal === true;
  if (terminal) {
    view.append(element('p', 'Terminal node reached.', 'muted'));
    for (const output of payload.outputs || []) {
      view.append(element('p', [output.label, output.content, output.url].filter(Boolean).join(' · ')));
    }
  } else {
    for (const edge of payload.edges || []) {
      const id = edge.id ?? edge.edge_id;
      const label = edge.label ?? edge.labels?.[0]?.text ?? ('Edge ' + id);
      const button = element('button', typeof label === 'string' ? label : 'Edge ' + id);
      button.dataset.unavailable = String(edge.available === false || edge.enabled === false);
      button.addEventListener('click', () => run(async () => {
        const data = await api('POST', '/execkernel/session/next', { session_id: $('session').value.trim(), edge_id: Number(id) });
        renderSession(data); notice('Transition applied by the engine.');
      }));
      const actions = element('div', '', 'actions');
      actions.append(button); view.append(actions);
    }
  }
  drawGraph();
}
$('connect').addEventListener('click', () => run(async () => {
  token = $('token').value.trim();
  $('token').value = '';
  if (!token) throw new Error('Enter the access token.');
  try { graph = await api('POST', '/execkernel/graph/inspect', { flow: $('graph').value.trim() }); }
  catch (error) { token = ''; throw error; }
  drawGraph(); notice('Graph loaded. You can start a session.');
}));
$('disconnect').addEventListener('click', () => {
  token = ''; graph = null; current = null; $('session').value = ''; $('counts').textContent = 'Not loaded';
  $('response').textContent = '—'; $('node').replaceChildren(element('p', 'No active session.', 'muted'));
  drawGraph(); notice('Disconnected. Persisted sessions have not been modified.'); updateControls();
});
$('start').addEventListener('click', () => run(async () => {
  renderSession(await api('POST', '/execkernel/session/start', { flow: $('graph').value.trim() }));
  notice('Session started.');
}));
$('status').addEventListener('click', () => run(async () => {
  const data = await api('GET', '/execkernel/sessions/' + encodeURIComponent($('session').value.trim()) + '/status');
  current = data.current_node; drawGraph(); notice('Status: node ' + current + ' · ' + (data.node_status || 'active'));
}));
$('resume').addEventListener('click', () => run(async () => {
  renderSession(await api('POST', '/execkernel/session/resume', { session_id: $('session').value.trim() }));
  notice('Session resumed from the server.');
}));
$('destroy').addEventListener('click', () => run(async () => {
  const data = await api('DELETE', '/execkernel/session/' + encodeURIComponent($('session').value.trim()));
  if (data.deleted !== true) throw new Error('The server did not confirm deletion.');
  $('session').value = ''; current = null; $('node').replaceChildren(element('p', 'Session deleted.', 'muted'));
  drawGraph(); notice('The server confirms deletion.');
}));
$('session').addEventListener('input', () => {
  current = null;
  $('node').replaceChildren(element('p', 'Resume the session to restore its options.', 'muted'));
  drawGraph(); updateControls();
});
updateControls();
