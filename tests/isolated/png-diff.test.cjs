// Offline controls for the visual-stability comparison: no site, no browser. Synthetic PNGs plus (when present) the real captures kept as evidence.
const assert=require('node:assert/strict'),zlib=require('node:zlib'),fs=require('node:fs'),path=require('node:path');
const {decodePng,pngDiff}=require('./png-diff.cjs');
const crcTable=Array.from({length:256},(_,n)=>{let c=n;for(let k=0;k<8;k++)c=c&1?0xedb88320^(c>>>1):c>>>1;return c>>>0;});
const crc=b=>{let c=0xffffffff;for(const x of b)c=crcTable[(c^x)&255]^(c>>>8);return (c^0xffffffff)>>>0;};
const chunk=(t,d)=>{const len=Buffer.alloc(4);len.writeUInt32BE(d.length);const td=Buffer.concat([Buffer.from(t),d]);const c=Buffer.alloc(4);c.writeUInt32BE(crc(td));return Buffer.concat([len,td,c]);};
function png(w,h,fn,filter=0){const rows=[];for(let y=0;y<h;y++){const line=Buffer.alloc(w*3);for(let x=0;x<w;x++){const [r,g,b]=fn(x,y);line[x*3]=r;line[x*3+1]=g;line[x*3+2]=b;}
  if(filter===1){const f=Buffer.from(line);for(let i=line.length-1;i>=3;i--)f[i]=(line[i]-line[i-3])&255;rows.push(Buffer.concat([Buffer.from([1]),f]));}else rows.push(Buffer.concat([Buffer.from([0]),line]));}
 const ih=Buffer.alloc(13);ih.writeUInt32BE(w,0);ih.writeUInt32BE(h,4);ih[8]=8;ih[9]=2;return Buffer.concat([Buffer.from([137,80,78,71,13,10,26,10]),chunk('IHDR',ih),chunk('IDAT',zlib.deflateSync(Buffer.concat(rows))),chunk('IEND',Buffer.alloc(0))]);}
const base=(x,y)=>[(x*7)&255,(y*5)&255,(x+y)&255];let n=0;const ok=(v,m)=>{assert.ok(v,m);n++;console.log('PASS: '+m);};
ok(pngDiff(png(20,10,base),png(20,10,base)).max_delta===0,'identical images have no difference');
ok(pngDiff(png(20,10,base,1),png(20,10,base,0)).max_delta===0,'the Sub filter decodes to the same pixels as the unfiltered encoding');
let d=pngDiff(png(20,10,base),png(20,10,(x,y)=>x===3&&y===4?[base(x,y)[0]+1,...base(x,y).slice(1)]:base(x,y)));ok(d.same_size&&d.differing===1&&d.max_delta===1,'a single 1/255 channel difference is measured exactly');
d=pngDiff(png(20,10,base),png(20,10,(x,y)=>[Math.min(255,base(x,y)[0]+40),...base(x,y).slice(1)]));ok(d.max_delta>8,'a visible (40/255) change exceeds the stability bound');
d=pngDiff(png(20,10,base),png(20,11,base));ok(d.same_size===false&&d.max_delta===255,'a different image size is never "stable"');
const real=process.argv[2];if(real&&fs.existsSync(real)){for(const v of ['mobile','tablet','desktop']){const a=path.join(real,v+'.png'),b=path.join(real,v+'-second.png');if(fs.existsSync(a)&&fs.existsSync(b)){const r=pngDiff(fs.readFileSync(a),fs.readFileSync(b));ok(r.same_size,'real '+v+' captures decode and share a size (max delta '+r.max_delta+')');}}}
console.log('PNG-DIFF TOTAL: '+n);
