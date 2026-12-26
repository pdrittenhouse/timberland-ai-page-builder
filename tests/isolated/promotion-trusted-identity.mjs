import fs from'node:fs';import path from'node:path';import assert from'node:assert/strict';import crypto from'node:crypto';
import{pathToFileURL}from'node:url';import{existsSync}from'node:fs';
// Container and disposable layouts keep the framework at ../../../framework; a plain clone selects it with TAIPB_TEST_FRAMEWORK_ROOT or a sibling.
const fwRoot=process.env.TAIPB_TEST_FRAMEWORK_ROOT||[path.resolve(import.meta.dirname,'../../../framework'),path.resolve(import.meta.dirname,'../../../timberland')].find(p=>existsSync(p+'/src/tools/project-promotion/reviewed-provenance.mjs'));
if(!fwRoot)throw new Error('No framework checkout found: set TAIPB_TEST_FRAMEWORK_ROOT');
const{loadReviewedSpec,deriveReviewedIdentity,REGENERABLE_SIBLINGS}=await import(pathToFileURL(fwRoot+'/src/tools/project-promotion/reviewed-provenance.mjs').href);
const hash=x=>crypto.createHash('sha256').update(x).digest('hex');
// hostTree: DIAGNOSTIC ORACLE ONLY (same exclusion/link semantics as plugin/includes/InstalledCode.php). It measures a physical tree and is never an
// identity source; see provisionTrustedIdentity below.
const HOST_DEV_DIRS=['.git','node_modules','.webpack-cache','.phpunit.cache'];
// Absolute symlink targets that only exist inside the disposable container, mapped to the declared repository they resolve to there (run.py: /framework).
const CONTAINER_LINKS={'/framework':'framework'};
// `overlays` maps a root-relative path to the physical host directory that is bind-mounted over it in the destination (run.py mounts the runtime plugin vendor over plugin/vendor).
export function hostTree(dir,roots,containerLinks={},overlays={}){const base=fs.realpathSync(dir),files={};const walk=(d,prefix)=>{for(const name of fs.readdirSync(d).sort()){if(d===base&&HOST_DEV_DIRS.includes(name)){assert.ok(!fs.lstatSync(path.join(d,name)).isSymbolicLink(),'authorized exclusion is a real directory');continue;}const f=path.join(d,name),rel=(prefix?prefix+'/':'')+name;if(Object.hasOwn(overlays,rel)){walk(fs.realpathSync(overlays[rel]),rel);continue;}const st=fs.lstatSync(f);if(st.isSymbolicLink()){const text=fs.readlinkSync(f);let owner=Object.hasOwn(containerLinks,text)?containerLinks[text]:undefined;if(owner===undefined){const target=fs.realpathSync(f);owner=Object.entries(roots).find(([,r])=>r===target)?.[0];}assert.ok(owner,'host link needs a declared repository root: '+rel);files[rel]={repository_ref:owner};}else if(st.isDirectory())walk(f,rel);else{assert.ok(st.isFile());if(!REGENERABLE_SIBLINGS.test(rel))files[rel]={sha256:hash(fs.readFileSync(f)),mode:st.mode&0o777};}}};walk(base,'');return files;}
/**
 * Provisions the trusted expected code identity from REVIEWED ARTIFACTS ONLY, before any destination inspect (area C; replaces the M1
 * stand-in that measured the already-assembled host trees with an empty base and a whole-tree patch).
 *   spec      private host file (PHASE9_REVIEWED_SPEC, default <root>/work/reviewed-identity-spec.json): per repository the recorded base commit,
 *             approved code-only patch + sha256, recorded reviewed tree id, optional build receipt / production vendor / protected private paths
 *   derive    in an independent scratch copy of each repository's .git (read-tree, apply --cached, write-tree; bytes/modes from Git objects)
 * Nothing here reads the destination or measures the working tree (hostTree above is a diagnostic oracle used only by its unit test).
 * The record is SYNTHETIC; real ownership/authorization stays external. An absent spec throws: there is no trust-on-first-use fallback.
 */
/** Repositories whose installed code is bound to reviewed artifacts in the native harness (must equal promotion-fixture.php code_roots): the framework, the plugin, the parent theme and the active child theme. */
export const VERIFIED_SCOPE=['framework','plugin','parent','child'];
export function provisionTrustedIdentity({root,env,control,save}){
const specFile=env.PHASE9_REVIEWED_SPEC||path.join(root,'work/reviewed-identity-spec.json');
const spec=loadReviewedSpec(specFile);
assert.deepEqual(spec.repositories.map(r=>r.repository).sort(),[...VERIFIED_SCOPE].sort(),'reviewed-spec-scope-mismatch');
const scratchRoot=path.join(root,'work/reviewed-scratch');
const {record,provenance}=deriveReviewedIdentity(spec,{destination:'fixture-destination',job:env.PHASE9_JOB,scratchRoot});
fs.writeFileSync(path.join(control,'expected-identity.json'),JSON.stringify(record),{mode:0o600});
return {record,provenance,spec,scratchRoot};}
