const assert = require('node:assert/strict');
const { ExecKernelClient, ExecKernelError } = require('../../vendor/execkernel/execkernel/Application/sdk/js');
const baseUrl = process.argv[2];
if (!baseUrl) throw new Error('Base URL required');

(async () => {
  const client = new ExecKernelClient({ baseUrl, flowId: 'demo-flow' });
  const graph = await client.inspect();
  assert.equal(graph.nodes.length, 2);
  assert.equal(graph.edges.length, 1);
  assert.equal(graph.labels.length, 2);
  const session = await client.startSession();
  assert.equal(session.currentPayload.nodeId, 1);
  assert.equal((await client.status(session.sessionId)).nodeStatus, 'active');
  const terminal = await session.selectEdge(10, { step: 'js' });
  assert.equal(terminal.type, 'terminal');
  assert.equal(terminal.nodeId, 2);
  assert.equal(session.context.step, 'js');
  assert.equal((await client.status(session.sessionId)).nodeStatus, 'terminal');
  const resumed = await client.restoreSession(session.sessionId);
  assert.equal(resumed.currentPayload.nodeId, 2);
  assert.equal(await client.destroy(session.sessionId), true);
  assert.equal(await client.destroy(session.sessionId), true); // Server-side idempotence.
  for (const [operation, code, status] of [
    [() => client.status(session.sessionId), 'EK-SESSION-001', 404],
    [() => client.restoreSession(session.sessionId), 'EK-SESSION-001', 404],
    [() => client.inspect('missing-flow'), 'EK-API-004', 404],
  ]) {
    await assert.rejects(operation, (error) => {
      assert.ok(error instanceof ExecKernelError);
      assert.equal(error.ekCode, code);
      assert.equal(error.context.http, status);
      assert.ok(error.context.trace_id);
      return true;
    });
  }
  console.log('JS SDK: inspect, start, next, active/terminal status, resume, destroy twice, 404 domain errors with trace — OK');
})().catch((error) => { console.error(error); process.exitCode = 1; });
