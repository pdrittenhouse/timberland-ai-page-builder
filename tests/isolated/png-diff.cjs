const assert=require('node:assert/strict');
const zlib=require('node:zlib');
function decodePng(buf){let i=8,idat=[],w,h,ct;while(i<buf.length){const n=buf.readUInt32BE(i),t=buf.toString('ascii',i+4,i+8),c=buf.subarray(i+8,i+8+n);i+=12+n;if(t==='IHDR'){w=c.readUInt32BE(0);h=c.readUInt32BE(4);ct=c[9];assert.equal(c[8],8);}if(t==='IDAT')idat.push(c);}
 const bpp={2:3,6:4}[ct],raw=zlib.inflateSync(Buffer.concat(idat)),rows=[];let prev=Buffer.alloc(w*bpp),p=0;
 for(let y=0;y<h;y++){const ft=raw[p],line=Buffer.from(raw.subarray(p+1,p+1+w*bpp));p+=1+w*bpp;for(let x=0;x<line.length;x++){const a=x>=bpp?line[x-bpp]:0,b=prev[x],c=x>=bpp?prev[x-bpp]:0;
  if(ft===1)line[x]=(line[x]+a)&255;else if(ft===2)line[x]=(line[x]+b)&255;else if(ft===3)line[x]=(line[x]+((a+b)>>1))&255;else if(ft===4){const pa=Math.abs(b-c),pb=Math.abs(a-c),pc=Math.abs(a+b-2*c);line[x]=(line[x]+(pa<=pb&&pa<=pc?a:pb<=pc?b:c))&255;}}
  rows.push(line);prev=line;}return {w,h,bpp,data:Buffer.concat(rows)};}
// Measured, bounded rasteriser noise: two captures of the same settled layout were observed to differ by <=5/255 per channel (up to ~11% of bytes at desktop width: dithering). The bound is amplitude, <=8/255; a visible change exceeds it.
function pngDiff(a,b){const A=decodePng(a),B=decodePng(b);if(A.w!==B.w||A.h!==B.h)return {same_size:false,differing:Infinity,max_delta:255,fraction:1};let d=0,m=0;for(let i=0;i<A.data.length;i++){const e=Math.abs(A.data[i]-B.data[i]);if(e){d++;if(e>m)m=e;}}return {same_size:true,differing:d,max_delta:m,fraction:d/A.data.length};}
module.exports={decodePng,pngDiff};
