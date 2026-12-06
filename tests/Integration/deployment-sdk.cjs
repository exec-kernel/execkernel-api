'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {ExecKernelClient,ExecKernelError}=require('../../vendor/execkernel/execkernel/Application/sdk/js');
(async()=>{
const client=new ExecKernelClient({baseUrl:process.argv[2],flowId:'demo-flow',apiKey:fs.readFileSync(process.argv[3],'utf8').trim()});
assert.equal((await client.inspect()).edges.length,1);
const s=await client.startSession({v:1.5});const r=await client.restoreSession(s.sessionId);
assert.equal(r.context.v,1.5);await r.selectEdge(10);
assert.equal(r.currentPayload.nodeId,2);assert.equal(r.context.v,1.5);
assert.equal((await client.status(s.sessionId)).nodeStatus,'terminal');
assert.equal(await client.destroy(s.sessionId),true);
await assert.rejects(()=>client.restoreSession(s.sessionId),e=>e instanceof ExecKernelError&&e.ekCode==='EK-SESSION-001'&&e.context.http===404&&!!e.context.trace_id);
console.log('JS SDK through real ingress/auth/FPM: PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
