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
    throw new Error((data.error?.code ?? response.status) + ' · ' + (data.error?.message ?? 'Error HTTP'));
  }
  return data;
}
async function run(action) {
  if (busy) return;
  busy = true;
  updateControls();
  try { await action(); }
  catch (error) { notice(error.message || 'Error de conexión'); }
  finally { busy = false; updateControls(); }
}
function drawGraph() {
  const view = $('graph-view');
  view.replaceChildren();
  if (!graph) { view.append(element('p', 'Sin grafo cargado.', 'muted')); return; }
  const nodes = graph.nodes || [];
  const edges = graph.edges || [];
  $('counts').textContent = nodes.length + ' nodos · ' + edges.length + ' edges';
  for (const node of nodes) {
    const row = element('div', '', 'graph-row' + (node.id === current ? ' current' : ''));
    row.append(element('span', 'Nodo ' + node.id + (node.isTerminal ? ' · Terminal' : '')));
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
  view.append(element('h3', payload.title || ('Nodo ' + (current ?? '—'))));
  if (payload.subtitle) view.append(element('p', payload.subtitle, 'muted'));
  if (payload.description) view.append(element('p', payload.description));
  const terminal = payload.type === 'terminal' || payload.is_terminal === true;
  if (terminal) {
    view.append(element('p', 'Nodo terminal alcanzado.', 'muted'));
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
        renderSession(data); notice('Transición aplicada por el motor.');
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
  if (!token) throw new Error('Introduce el token de acceso.');
  try { graph = await api('POST', '/execkernel/graph/inspect', { flow: $('graph').value.trim() }); }
  catch (error) { token = ''; throw error; }
  drawGraph(); notice('Grafo cargado. Puedes iniciar una sesión.');
}));
$('disconnect').addEventListener('click', () => {
  token = ''; graph = null; current = null; $('session').value = ''; $('counts').textContent = 'Sin cargar';
  $('response').textContent = '—'; $('node').replaceChildren(element('p', 'Sin sesión activa.', 'muted'));
  drawGraph(); notice('Desconectado. No se han modificado las sesiones persistidas.'); updateControls();
});
$('start').addEventListener('click', () => run(async () => {
  renderSession(await api('POST', '/execkernel/session/start', { flow: $('graph').value.trim() }));
  notice('Sesión iniciada.');
}));
$('status').addEventListener('click', () => run(async () => {
  const data = await api('GET', '/execkernel/sessions/' + encodeURIComponent($('session').value.trim()) + '/status');
  current = data.current_node; drawGraph(); notice('Estado: nodo ' + current + ' · ' + (data.node_status || 'activo'));
}));
$('resume').addEventListener('click', () => run(async () => {
  renderSession(await api('POST', '/execkernel/session/resume', { session_id: $('session').value.trim() }));
  notice('Sesión reanudada desde el servidor.');
}));
$('destroy').addEventListener('click', () => run(async () => {
  const data = await api('DELETE', '/execkernel/session/' + encodeURIComponent($('session').value.trim()));
  if (data.deleted !== true) throw new Error('El servidor no confirmó la eliminación.');
  $('session').value = ''; current = null; $('node').replaceChildren(element('p', 'Sesión eliminada.', 'muted'));
  drawGraph(); notice('El servidor confirma la eliminación.');
}));
$('session').addEventListener('input', () => {
  current = null;
  $('node').replaceChildren(element('p', 'Reanuda la sesión para recuperar sus opciones.', 'muted'));
  drawGraph(); updateControls();
});
updateControls();
