'use strict';
const assert=require('node:assert/strict');
const {ExecKernelClient,ExecKernelError}=require('../../vendor/execkernel/execkernel/Application/sdk/js');
const baseUrl=process.argv[2];
(async()=>{
 const client=new ExecKernelClient({baseUrl,flowId:'wire-audit'});
 const expectRemote=async(fn,code,http)=>assert.rejects(fn,e=>{
   assert.ok(e instanceof ExecKernelError);assert.equal(e.ekCode,code);
   assert.equal(e.context.http,http);assert.ok(e.context.trace_id);return true;
 });
 const graph=await client.inspect();
 assert.deepEqual(graph.edges.map(e=>e.id),[0,-9,-10]);
 const s=await client.startSession({n:1});
 const id=s.sessionId;
 assert.equal(s.currentPayload.nodeId,-5);
 assert.equal((await client.status(id)).nodeStatus,'active');
 await s.selectEdge(0);
 assert.equal(s.currentPayload.nodeId,0);
 // JS Number 1.0 is serialized as 1; it cannot masquerade as a PHP float.
 await expectRemote(()=>s.selectEdge(-9,{n:1.0}),'EK-SEC-NAV-002',403);
 await expectRemote(()=>s.selectEdge(-99),'EK-SEC-NAV-001',400);
 assert.equal(s.currentPayload.nodeId,0);
 assert.equal((await client.restoreSession(id)).currentPayload.nodeId,0);
 await s.selectEdge(-10,{n:1.5});
 assert.equal(s.currentPayload.nodeId,9);
 assert.equal(s.context.n,1.5);
 assert.equal((await client.status(id)).nodeStatus,'terminal');
 const t=await client.restoreSession(id);
 assert.equal(t.currentPayload.nodeId,9);assert.equal(t.context.n,1.5);
 assert.equal(await client.destroy(id),true);assert.equal(await client.destroy(id),true);
 await expectRemote(()=>client.restoreSession(id),'EK-SESSION-001',404);
 await expectRemote(()=>client.inspect('missing'),'EK-API-004',404);
 console.log('JS HTTP: signed 0/-10, integral Number denial and fractional float allowance, domain error codes, correlation, all six routes OK');
})().catch(e=>{console.error(e);process.exitCode=1;});
