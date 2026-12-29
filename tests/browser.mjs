// Node 22+ and OpenSSL. Run from the extracted archive with node tests/browser.mjs.
import { readFileSync,writeFileSync,mkdtempSync,rmSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import assert from 'node:assert/strict';
import vm from 'node:vm';
const tpl=readFileSync(new URL('../Servicessl/templates/client/mod_servicessl_manage.html.twig',import.meta.url),'utf8');
const code=tpl.split('<script>')[1].split('</script>')[0];
new vm.Script(code);
const generate=vm.runInNewContext('('+code.slice(code.indexOf('async function generateCSR'),code.indexOf('const generate = find'))+')',{crypto,Uint8Array,TextEncoder,btoa});
const dir=process.env.TEST_OUTPUT || mkdtempSync(join(tmpdir(),'ssl-test-'));
try {
 for(const [name,names] of Object.entries({single:['example.org'],wildcard:['example.org','*.example.org']})){
   const {key,csr}=await generate(names);
   const request=join(dir,name+'.csr'), privateKey=join(dir,name+'.key');
   writeFileSync(request,csr);writeFileSync(privateKey,key,{mode:0o600});
   const openssl=(...args)=>execFileSync('openssl',args,{encoding:'utf8'});
   const info=openssl('req','-in',request,'-noout','-verify','-text');
   assert.ok(info.includes(names.map(n=>'DNS:'+n).join(', ')));
   assert.equal(openssl('req','-in',request,'-noout','-pubkey'),openssl('pkey','-in',privateKey,'-pubout'));
   console.log(name+' request and matching key OK');
 }
} finally { if(!process.env.TEST_OUTPUT)rmSync(dir,{recursive:true,force:true}); }
