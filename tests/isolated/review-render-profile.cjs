// Deterministic rendering profile for the REVIEW test browser only (pixel-exact review captures). Lighthouse/performance measurement does not use this file and keeps its own settings.
// Why: the same fixture image rasterises to two different (each internally stable) pixel results depending on the browser's raster path (default GPU path vs software raster); a
// capture taken on one path and compared with one taken on the other differs by +-1 colour level in a few pixels. Pinning ONE path makes every capture of unchanged content identical,
// so the comparison keeps pixel_channel 0 and exact unrelated-region preservation. See evidence: raster-path diagnosis (default vs --disable-gpu, 12 contexts x 3 captures each).
const assert=require('node:assert/strict'),crypto=require('node:crypto'),fs=require('node:fs');
const PROFILE=Object.freeze({
 id:'review-software-raster/1',
 executable_version:'158.0.8127.108',         // the system Google Chrome the review execution has always used (PHASE2_BROWSER_EXECUTABLE); any other build is refused (a browser update must be a deliberate, re-verified change)
 args:Object.freeze(['--disable-gpu','--force-color-profile=srgb']),
 color_profile:'srgb',
 raster:'software (GPU disabled)',
 viewport_and_scale:'fixed per capture profile (desktop 1280x900, mobile 390x844, deviceScaleFactor 1)',
});
const launchOptions=executablePath=>({headless:true,executablePath,args:[...PROFILE.args]});
// Records what the browser ACTUALLY does, not what was asked: version, argv, executable hash, and a WebGL probe (no GPU-backed renderer may exist under this profile).
async function recordProfile(browser,executablePath,out,options={}){
 if(!options.parityOnly)assert.equal(browser.version(),PROFILE.executable_version,'review rendering profile pins browser '+PROFILE.executable_version+', got '+browser.version());

 const context=await browser.newContext(),page=await context.newPage();let gpu;
 try{await page.setContent('<canvas id=c></canvas>');gpu=await page.evaluate(()=>{const gl=document.getElementById('c').getContext('webgl');if(!gl)return {webgl:null};const e=gl.getExtension('WEBGL_debug_renderer_info');return {webgl:e?gl.getParameter(e.UNMASKED_RENDERER_WEBGL):gl.getParameter(gl.RENDERER)};});}finally{await context.close();}
 assert.equal(gpu.webgl,null,'GPU rasterisation must be disabled under the review rendering profile (a WebGL renderer was available: '+gpu.webgl+')');
 const record={profile:PROFILE.id,parity_only:Boolean(options.parityOnly),executable:executablePath,executable_sha256:crypto.createHash('sha256').update(fs.readFileSync(executablePath)).digest('hex'),version:browser.version(),args:[...PROFILE.args],color_profile:PROFILE.color_profile,raster:PROFILE.raster,observed:{webgl_renderer:gpu.webgl,gpu_disabled:true},viewport_and_scale:PROFILE.viewport_and_scale};
 if(out)fs.writeFileSync(out,JSON.stringify(record,null,2)+'\n');
 return record;
}
module.exports={PROFILE,launchOptions,recordProfile};
