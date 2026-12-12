// Offline determinism evidence for the review rendering profile (no WordPress, no network). Run with node; exits non-zero on any failed expectation.
//   A  repeated captures of unchanged content, across fresh browser contexts AND across fresh browser launches, are byte-identical
//   B  a deliberately changed pixel still fails the exact (pixel_channel 0) comparison
//   C  a changed image resource (one colour level in one channel of one pixel) still fails it
//   D  mismatched dimensions are still refused, never resized
// Env: PHASE2_BROWSER_EXECUTABLE (the pinned review browser), PROBE_OUT (evidence directory), optional PARITY_EXECUTABLE (another build: its profile capture must hash identically, informational only).
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),assert=require('node:assert/strict');
const {chromium}=require('playwright'),profile=require('./review-render-profile.cjs');
const exe=process.env.PHASE2_BROWSER_EXECUTABLE,out=process.env.PROBE_OUT;assert.ok(exe&&out,'PHASE2_BROWSER_EXECUTABLE and PROBE_OUT are required');fs.mkdirSync(out,{recursive:true});
const sha=b=>crypto.createHash('sha256').update(b).digest('hex');let passed=0;const ok=(v,n)=>{assert.ok(v,n);passed++;console.log('DETERMINISM PASS: '+n);};
const media=path.resolve(__dirname,'../Fixture/media');const webp=fs.readFileSync(path.join(media,'fixture.webp')).toString('base64');
const page=(src,pad=607.4375)=>`<style>body{margin:0}.pad{height:${pad}px}.media{margin-left:21px;width:348px;height:64px;padding:8px;box-sizing:border-box}img{display:block;width:64px;height:48px}</style><div class=pad></div><section class=media><img src="${src}"></section>`;
async function capture(browser,src){const ctx=await browser.newContext({viewport:{width:390,height:844},deviceScaleFactor:1,serviceWorkers:'block'});try{const p=await ctx.newPage();await p.setContent(page(src));await p.locator('img').evaluate(i=>i.decode());return await p.locator('.media').screenshot({animations:'disabled',scale:'device'});}finally{await ctx.close();}}
(async()=>{
 const hashes=[],records=[];let first;
 for(let launch=0;launch<3;launch++){
  const browser=await chromium.launch(profile.launchOptions(exe));
  try{records.push(await profile.recordProfile(browser,exe,launch===0?path.join(out,'rendering-profile.json'):null));
   for(let c=0;c<6;c++)for(let n=0;n<3;n++){const png=await capture(browser,'data:image/webp;base64,'+webp);hashes.push(sha(png));first??=png;}
   if(launch===0){
    const {comparePixels}=await import(path.resolve(__dirname,'../../../framework/tests/visual/design-review.mjs'));const analysis=await browser.newPage();
    try{
     const same=await comparePixels(analysis,first,first,0);ok(same.comparable&&same.changed_pixels===0,'A: a capture compared with itself has 0 changed pixels at tolerance 0');
     const mutate=async(png,fn)=>Buffer.from(await analysis.evaluate(async({b64,body})=>{const i=new Image();i.src='data:image/png;base64,'+b64;await i.decode();const c=document.createElement('canvas');c.width=i.width;c.height=i.height;const x=c.getContext('2d');x.drawImage(i,0,0);const d=x.getImageData(0,0,c.width,c.height);new Function('d','return ('+body+')(d)')(d);x.putImageData(d,0,0);return c.toDataURL('image/png').split(',')[1];},{b64:png.toString('base64'),body:fn}),'base64');
     const oneLevel=await mutate(first,'d=>{d.data[1000]=(d.data[1000]+1)%256}');const changed=await comparePixels(analysis,first,oneLevel,0);ok(changed.changed_pixels===1,'B: a single pixel changed by ONE colour level is detected at pixel_channel 0 (changed_pixels='+changed.changed_pixels+')');
     // C: the image RESOURCE itself changes by one level in one pixel; the capture of that page must differ from the unchanged one
     const pngSrc=fs.readFileSync(path.join(media,'fixture.png'));const base=await mutate(pngSrc,'d=>{}');const resource=await mutate(pngSrc,'d=>{d.data[4]=(d.data[4]+1)%256}');
     const a=await capture(browser,'data:image/png;base64,'+base.toString('base64')),b=await capture(browser,'data:image/png;base64,'+resource.toString('base64'));
     const resDiff=await comparePixels(analysis,a,b,0);ok(resDiff.comparable&&resDiff.changed_pixels>0&&sha(a)!==sha(b),'C: a changed image resource produces a different capture that the exact comparison reports (changed_pixels='+resDiff.changed_pixels+', hashes differ='+(sha(a)!==sha(b))+')');
     const mism=await comparePixels(analysis,first,fs.readFileSync(path.join(media,'fixture.png')),0);ok(mism.comparable===false,'D: mismatched dimensions are refused as not comparable, never resized');
    }finally{await analysis.close();}
   }
  }finally{await browser.close();}
 }
 const unique=[...new Set(hashes)];ok(hashes.length===54&&unique.length===1,'A: 54 captures (3 fresh browser launches x 6 fresh contexts x 3 captures) of unchanged content are byte-identical: '+unique[0]);
 ok(records.every(r=>r.observed.gpu_disabled&&r.args.includes('--disable-gpu')&&r.args.includes('--force-color-profile=srgb')),'the profile was recorded from the running browser on every launch (version, argv, GPU state)');
 let parity=null;
 if(process.env.PARITY_EXECUTABLE){const b=await chromium.launch(profile.launchOptions(process.env.PARITY_EXECUTABLE));try{const r=await profile.recordProfile(b,process.env.PARITY_EXECUTABLE,null,{parityOnly:true});const h=sha(await capture(b,'data:image/webp;base64,'+webp));parity={version:r.version,capture_sha256:h,identical:h===unique[0]};ok(parity.identical,'parity: '+r.version+' under the same profile produces the identical capture');}finally{await b.close();}}
 // Observation (not an assertion: it depends on the machine having a GPU path at all): what the DEFAULT raster path produces for the same content. This is the diagnosed cause of the earlier +-1 level difference.
 let defaultPath=null;{const b=await chromium.launch({headless:true,executablePath:exe});try{const h=sha(await capture(b,'data:image/webp;base64,'+webp));defaultPath={capture_sha256:h,differs_from_profile:h!==unique[0],note:'observation only'};console.log('DETERMINISM OBSERVATION: default raster path capture '+h+(h!==unique[0]?' DIFFERS from':' equals')+' the profile capture');}finally{await b.close();}}
 fs.writeFileSync(path.join(out,'determinism.json'),JSON.stringify({profile:profile.PROFILE.id,capture_sha256:unique,parity,default_path_observation:defaultPath,captures:hashes.length,launches:3,contexts_per_launch:6,captures_per_context:3,expectations_passed:passed},null,2)+'\n');
 console.log('DETERMINISM TOTAL: '+passed+' passed, 0 failed');
})().catch(e=>{console.error(e&&e.stack||e);console.log('DETERMINISM FAILED');process.exit(1);});
