import test from 'node:test';
import assert from 'node:assert/strict';
import {existsSync} from 'node:fs';
import {soundEventKey,notificationSound,soundUrl} from '../resources/js/Pages/Tasks/notificationSounds.mjs';

test('notification actions select the supplied default sound assets',()=>{
 const cases=[['New task','created','create-task.wav'],['Task requested','created','create-task.wav'],['Submitted for review','submitted','task-submitted.wav'],['Task approved','approved','accepted.wav'],['Handover accepted','approved','accepted.wav'],['Task denied','denied','denied.wav'],['Revision requested','revision','send_back.wav'],['Task returned','revision','send_back.wav'],['Task overdue','overdue','overdue.mp3'],['Follow-up sent','followup','follow-up.mp3'],['Ping received','ping','ping.wav'],['Reminder','ping','ping.wav']];
 for(const [action,key,file] of cases){
  assert.equal(soundEventKey(action),key);
  assert.equal(notificationSound(action),file);
  assert.equal(soundUrl(key,{enabled:true,events:{}}),`/sounds/tasks/${file}`);
  assert.ok(existsSync(new URL(`../public/sounds/tasks/${file}`,import.meta.url)));
 }
});
test('mute and custom overrides remain effective',()=>{
 assert.equal(soundUrl('overdue',{enabled:false,events:{}}),null);
 assert.equal(soundUrl('revision',{enabled:true,events:{revision:{enabled:false}}}),null);
 assert.equal(soundUrl('followup',{enabled:true,events:{followup:{source:'upload',file:'data:audio/mp3;base64,example'}}}),'data:audio/mp3;base64,example');
 assert.equal(notificationSound('Unrelated update'),null);
});

import {notificationPlayback} from '../resources/js/Pages/Tasks/notificationSounds.mjs';
test('special mode uses a 1 in 1000 threshold and preserves the normal profile',()=>{
 const settings={enabled:true,volume:65,events:{},specialMode:{enabled:true,volume:40,events:{created:{source:'link',url:'https://example.com/special.mp3'}}}};
 assert.deepEqual(notificationPlayback([{action:'New task'}],settings,()=>0.000999),{url:'https://example.com/special.mp3',volume:40});
 assert.deepEqual(notificationPlayback([{action:'New task'}],settings,()=>0.001),{url:'/sounds/tasks/create-task.wav',volume:65});
 assert.deepEqual(notificationPlayback([{action:'New task'}],{...settings,specialMode:{...settings.specialMode,enabled:false}},()=>0),{url:'/sounds/tasks/create-task.wav',volume:65});
 assert.equal(notificationPlayback([{action:'New task'}],{...settings,enabled:false},()=>{throw new Error('Muted sound must not roll');}),null);
 assert.equal(notificationPlayback([{action:'New task'}],{...settings,events:{created:{enabled:false}}},()=>0),null);
});
test('special mode falls back without a replacement and rolls once per batch',()=>{
 let rolls=0;
 const settings={enabled:true,volume:65,events:{},specialMode:{enabled:true,events:{created:{source:'upload',file:'data:audio/wav;base64,test'}}}};
 assert.equal(notificationPlayback([{action:'New task'},{action:'Task overdue'}],settings,()=>{rolls++;return 0;}).url,'data:audio/wav;base64,test');
 assert.equal(rolls,2);
 for(const events of [{},{created:{source:'default'}},{created:{source:'link',url:'http://example.com/no.mp3'}},{created:{source:'upload'}},{created:{enabled:false,source:'upload',file:'data:test'}}]) {
  assert.equal(notificationPlayback([{action:'New task'}],{...settings,specialMode:{enabled:true,events}},()=>0).url,'/sounds/tasks/create-task.wav');
 }
});

test('special pool can replace any event and chooses equally from enabled valid entries',()=>{
 const settings={enabled:true,volume:65,events:{},specialMode:{enabled:true,volume:50,sounds:[
  {id:'a',source:'link',url:'https://example.com/a.mp3'},
  {id:'b',source:'link',url:'https://example.com/b.mp3'},
  {id:'off',enabled:false,source:'link',url:'https://example.com/off.mp3'}]}};
 for(const action of ['New task','Task overdue','Task approved','Revision requested','Ping']){
  let values=[0,0];assert.equal(notificationPlayback([{action}],settings,()=>values.shift()).url,'https://example.com/a.mp3');
  values=[0,0.99];assert.equal(notificationPlayback([{action}],settings,()=>values.shift()).url,'https://example.com/b.mp3');
 }
 assert.equal(notificationPlayback([{action:'Ping'}],{...settings,specialMode:{enabled:true,sounds:[]}},()=>0).url,'/sounds/tasks/ping.wav');
});

test('test mode changes the hit threshold to 50 percent and can restore the original rate',()=>{
 const normal={enabled:true,volume:65,events:{},specialMode:{enabled:true,testMode:false,sounds:[{source:'link',url:'https://example.com/special.mp3'}]}};
 const testing={...normal,specialMode:{...normal.specialMode,testMode:true}};
 const play=(settings,roll)=>notificationPlayback([{action:'Ping'}],settings,()=>roll).url;
 assert.equal(play(testing,0.499999),'https://example.com/special.mp3');
 assert.equal(play(testing,0.5),'/sounds/tasks/ping.wav');
 assert.equal(play(normal,0.499999),'/sounds/tasks/ping.wav');
 assert.equal(play(normal,0.000999),'https://example.com/special.mp3');
 assert.equal(play(normal,0.001),'/sounds/tasks/ping.wav');
 assert.equal(notificationPlayback([{action:'Ping'}],{...testing,enabled:false},()=>0),null);
 assert.equal(play({...testing,specialMode:{...testing.specialMode,enabled:false}},0),'/sounds/tasks/ping.wav');
});

import {bundledSpecialSounds} from '../resources/js/Pages/Tasks/bundledSpecialSounds.mjs';
import {readSoundSettings,specialSoundUrl} from '../resources/js/Pages/Tasks/notificationSounds.mjs';
test('all ten special defaults are bundled and resolve without local uploads',()=>{
 assert.equal(bundledSpecialSounds.length,10);
 for(const row of bundledSpecialSounds){
  assert.equal(specialSoundUrl(row),row.url);
  assert.ok(existsSync(new URL(`../public${row.url}`,import.meta.url)));
 }
 assert.equal(specialSoundUrl({source:'bundled',url:'/not-a-bundled-file.mp3'}),null);
 const settings=readSoundSettings();
 assert.equal(settings.specialMode.sounds.length,10);
 assert.equal(settings.specialMode.enabled,true);
 assert.equal(settings.specialMode.testMode,false);
 assert.equal(notificationPlayback([{action:'Ping'}],{...settings,specialMode:{...settings.specialMode,enabled:true}},()=>0).url,bundledSpecialSounds[0].url);
});
