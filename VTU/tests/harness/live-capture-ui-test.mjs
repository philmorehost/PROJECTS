import fs from 'node:fs';
import {JSDOM} from 'jsdom';
import assert from 'node:assert/strict';
const tick=()=>new Promise(r=>setTimeout(r,0));
for(const edition of ['SAAS','NON-SAAS']) for(const mode of ['photo','video','denied','unsupported','oversized','cancel']) {
 const moving=mode==='video'||mode==='oversized';
 const dom=new JSDOM(`<form><div data-live-capture="${moving?'video':'photo'}"><input type="file" hidden><video hidden></video><img hidden><button type="button" data-camera-start>Start</button><button type="button" data-camera-shot hidden>Take</button><button type="button" data-camera-reset hidden>Retake</button><p role="status"></p></div></form>`,{url:'https://tenant.test',runScripts:'outside-only'});
 const w=dom.window,d=w.document;let stopped=0,recording;
 Object.defineProperty(w,'isSecureContext',{value:mode!=='unsupported'});
 Object.defineProperty(w.navigator,'mediaDevices',{value:{getUserMedia:async opts=>{if(mode==='denied')throw new Error('Permission denied');assert.equal(opts.audio,moving);assert.equal(opts.video.width.max,960);return {getTracks:()=>[{stop:()=>stopped++}]};}}});
 w.HTMLMediaElement.prototype.play=async()=>{};
 Object.defineProperty(w.HTMLVideoElement.prototype,'videoWidth',{get:()=>1280});Object.defineProperty(w.HTMLVideoElement.prototype,'videoHeight',{get:()=>720});
 w.HTMLCanvasElement.prototype.getContext=()=>({drawImage:()=>{}});w.HTMLCanvasElement.prototype.toBlob=function(cb,type,quality){assert.equal(this.width,960);assert.equal(quality,.78);cb(new w.Blob(['jpeg'],{type}));};
 w.DataTransfer=class{constructor(){this.items={add:f=>this.files=[f]};this.files=[];}};
 Object.defineProperty(d.querySelector('input'),'files',{writable:true,value:[]});
 w.URL.createObjectURL=()=> 'blob:preview';w.URL.revokeObjectURL=()=>{};
 w.MediaRecorder=class {static isTypeSupported(){return true;} constructor(s,opts){assert.equal(opts.videoBitsPerSecond,500000);this.mimeType=opts.mimeType;this.state='inactive';recording=this;}start(){this.state='recording';}stop(){this.state='inactive';const blob=new w.Blob([mode==='oversized'?'x'.repeat(3*1024*1024+1):'video'],{type:'video/webm'});this.ondataavailable({data:blob});this.onstop();}};
 w.eval(fs.readFileSync(`VTU/DGV7.0-${edition}/asset/bc-live-capture.js`,'utf8'));
 d.querySelector('[data-camera-start]').click();await tick();await tick();
 if(['denied','unsupported'].includes(mode)){assert.equal(d.querySelector('input').files.length,0);assert.match(d.querySelector('[role=status]').textContent,/Gallery uploads are not accepted/);}
 else if(mode==='cancel'){d.querySelector('[data-camera-reset]').click();assert.ok(stopped);assert.equal(d.querySelector('input').files.length,0);}
 else {
  const e=new w.Event('submit',{cancelable:true});d.querySelector('form').dispatchEvent(e);assert.equal(e.defaultPrevented,true);
  if(moving)recording.stop();else d.querySelector('[data-camera-shot]').click();await tick();
  if(mode==='oversized'){assert.equal(d.querySelector('input').files.length,0);assert.match(d.querySelector('[role=status]').textContent,/too large/);}
  else {assert.equal(d.querySelector('input').files.length,1);assert.match(d.querySelector('[role=status]').textContent,/Captured/);assert.ok(stopped);}
 }
 w.dispatchEvent(new w.Event('pagehide'));w.close();console.log(`PASS ${edition} live capture ${mode}`);
}

// Mouth-opening + voice ("HI") verification with real canvas pixel inspection
for(const edition of ['SAAS','NON-SAAS']) for(const scenario of ['hi-mouth-ok','hi-mouth-closed','hi-silent']) {
 const dom=new JSDOM(`<form><div data-live-capture="video"><input type="file" hidden><div data-camera-stage hidden><video hidden></video><div data-face-overlay hidden><div data-face-oval></div><div data-prompt-pill></div><div data-mic-wrap><span data-mic-bar></span><span data-mouth-badge></span></div></div></div><img hidden><button type="button" data-camera-start>Start</button><button type="button" data-camera-reset hidden>Retake</button><p role="status"></p></div></form>`,{url:'https://tenant.test',runScripts:'outside-only',pretendToBeVisual:true});
 const w=dom.window,d=w.document;let recording,frameTick=0,micTick=0;
 Object.defineProperty(w,'isSecureContext',{value:true});
 Object.defineProperty(w.navigator,'mediaDevices',{value:{getUserMedia:async ()=>({getAudioTracks:()=>[{}],getTracks:()=>[{stop:()=>{}}]})}});
 w.HTMLMediaElement.prototype.play=async()=>{};
 Object.defineProperty(w.HTMLVideoElement.prototype,'videoWidth',{get:()=>480});
 Object.defineProperty(w.HTMLVideoElement.prototype,'videoHeight',{get:()=>360});
 w.AudioContext=class{
  createMediaStreamSource(){return {connect:()=>{}};}
  createAnalyser(){return {fftSize:256,frequencyBinCount:128,getByteTimeDomainData:buf=>{
   micTick++;
   const dev=scenario==='hi-silent'?0:(micTick>6?26:1);
   for(let i=0;i<buf.length;i++)buf[i]=128+(i%2===0?dev:-dev);
  }};}
  close(){}
 };
 w.HTMLCanvasElement.prototype.getContext=function(){
  const cvs=this;
  return {
   drawImage:()=>{},
   getImageData:(sx,sy,sw,sh)=>{
    const data=new Uint8ClampedArray(sw*sh*4);
    if(sw===64&&sh===48){
     for(let y=0;y<sh;y++)for(let x=0;x<sw;x++){
      const i=(y*sw+x)*4;const nx=(x/sw-0.5)/0.27,ny=(y/sh-0.48)/0.36;
      const inOval=nx*nx+ny*ny<=1;
      const edge=((x+y)%2)*24;
      data[i]=inOval?175+edge:70;data[i+1]=inOval?125+edge:70;data[i+2]=inOval?95+edge:70;data[i+3]=255;
     }
    } else {
     frameTick++;
     const isOpen=scenario!=='hi-mouth-closed'&&frameTick>3;
     for(let y=0;y<sh;y++)for(let x=0;x<sw;x++){
      const i=(y*sw+x)*4;
      const inMouth=isOpen&&x>=6&&x<=17&&y>=5&&y<=12;
      const v=inMouth?35:185;
      data[i]=v;data[i+1]=inMouth?28:140;data[i+2]=inMouth?25:115;data[i+3]=255;
     }
    }
    return {data};
   }
  };
 };
 w.DataTransfer=class{constructor(){this.items={add:f=>this.files=[f]};this.files=[];}};
 Object.defineProperty(d.querySelector('input'),'files',{writable:true,value:[]});
 w.URL.createObjectURL=()=> 'blob:preview';w.URL.revokeObjectURL=()=>{};
 w.MediaRecorder=class{static isTypeSupported(){return true;} constructor(s,opts){this.mimeType=opts.mimeType;this.state='inactive';recording=this;}start(){this.state='recording';}stop(){this.state='inactive';this.ondataavailable({data:new w.Blob(['x'.repeat(2048)],{type:'video/webm'})});this.onstop();}};
 w.eval(fs.readFileSync(`VTU/DGV7.0-${edition}/asset/bc-live-capture.js`,'utf8'));
 d.querySelector('[data-camera-start]').click();
 await new Promise(r=>setTimeout(r,1200));
 recording.stop();await tick();
 const st=d.querySelector('[role=status]').textContent;
 if(scenario==='hi-mouth-ok'){
  assert.equal(d.querySelector('input').files.length,1);
  assert.match(st,/Mouth open detected/);
  assert.match(st,/Audio voice detected/);
 } else if(scenario==='hi-mouth-closed'){
  assert.equal(d.querySelector('input').files.length,0);
  assert.match(st,/Mouth opening not detected/);
 } else {
  assert.equal(d.querySelector('input').files.length,0);
  assert.match(st,/No voice detected/);
 }
 w.dispatchEvent(new w.Event('pagehide'));w.close();console.log(`PASS ${edition} live capture ${scenario}`);
}
