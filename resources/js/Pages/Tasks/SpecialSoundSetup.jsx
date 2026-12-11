import {bundledSpecialSounds} from './bundledSpecialSounds.mjs';
import {useEffect,useRef,useState} from 'react';
import {readSoundSettings,saveSoundSettings,specialSoundList,specialSoundUrl} from './notificationSounds.mjs';
export default function SpecialSoundSetup({canEdit}) {
    const [settings,setSettings]=useState(()=>{const saved=readSoundSettings().specialMode||{};return {enabled:true,volume:65,testMode:false,...saved,sounds:specialSoundList(saved)};});
    const [message,setMessage]=useState('');
    const audio=useRef(null);
    useEffect(()=>()=>audio.current?.pause(),[]);
    const edit=next=>{setSettings(next);setMessage('');};
    const update=(id,value)=>{setSettings(previous=>({...previous,sounds:previous.sounds.map(row=>row.id===id?{...row,...value}:row)}));setMessage('');};
    const upload=async(id,file)=>{
        if(!file)return;
        if(!/\.(mp3|wav|ogg|m4a|flac)$/i.test(file.name)||file.size>250*1024){setMessage('Choose an MP3, WAV, OGG, M4A or FLAC file no larger than 250 KB.');return;}
        try{const value=await new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(reader.result);reader.onerror=reject;reader.readAsDataURL(file);});update(id,{file:value,fileName:file.name});}
        catch{setMessage('The audio file could not be read.');}
    };
    const preview=async row=>{
        const url=specialSoundUrl({...row,enabled:true});
        if(!url){setMessage('Choose a file or enter a valid HTTPS audio link first.');return;}
        audio.current?.pause();audio.current=new Audio(url);audio.current.volume=settings.volume/100;
        try{await audio.current.play();setMessage('');}catch{setMessage('Could not play this sound. Check that the file or link is accessible audio.');}
    };
    const save=e=>{
        e.preventDefault();
        if(settings.sounds.some(row=>!specialSoundUrl({...row,enabled:true}))){setMessage('Complete or remove each sound before saving.');return;}
        try{const {events,...poolSettings}=settings;saveSoundSettings({...readSoundSettings(),specialMode:poolSettings});setMessage('Special Mode settings saved.');}catch{setMessage('Could not save. Browser storage may be full.');}
    };
    return <form onSubmit={save}><h3>Best Interns Special Mode</h3>
        <p>Add any special sounds below. Each notification playback has a {settings.testMode?'50/50 chance (50%)':'1 in 1,000 chance (0.1%)'} to use one enabled sound chosen randomly from this list, regardless of its notification type.</p>
        <p className="tm-form-note">Bundled sounds are included with the project. Additional uploads and settings apply to Task Module and IT ticketing alerts in this browser. Muted notifications remain silent. Each enabled sound has an equal chance after Special Mode triggers.</p>
        <fieldset disabled={!canEdit} style={{border:0,padding:0,margin:0}}>
            <div className="tm-setup-toolbar"><label><input type="checkbox" checked={settings.enabled} onChange={e=>edit({...settings,enabled:e.target.checked})}/> Enable Best Interns Special Mode</label><label>Volume: {settings.volume}%<input type="range" min="0" max="100" value={settings.volume} onChange={e=>edit({...settings,volume:Number(e.target.value)})}/></label></div>
            <div className="tm-special-test-mode">
                <label><input type="checkbox" checked={settings.testMode===true} onChange={e=>edit({...settings,testMode:e.target.checked})}/> Test Mode — 50/50 Chance</label>
                <p role="status">{settings.testMode?'Testing: 50% chance of a special sound. Turn this off to restore the original 0.1% chance.':'Original rate: 1 in 1,000 (0.1%). Enable Test Mode to try a 50/50 chance.'} Save Special Sounds to apply changes.</p>
                <p>Special Mode must also be enabled, with at least one enabled sound. This affects notification playback in this browser.</p>
            </div>
            <div className="tm-table-scroll"><table className="tm-table"><thead><tr><th>Sound Name</th><th>Enabled</th><th>Sound Source</th><th>Actions</th></tr></thead><tbody>{settings.sounds.map((row,index)=><tr key={row.id}>
                <td><input aria-label={`Sound ${index+1} name`} maxLength={100} value={row.name||''} onChange={e=>update(row.id,{name:e.target.value})}/></td>
                <td><input type="checkbox" aria-label={`Enable sound ${index+1}`} checked={row.enabled!==false} onChange={e=>update(row.id,{enabled:e.target.checked})}/></td>
                <td><div style={{display:'grid',gap:8,minWidth:200}}><select aria-label={`Sound ${index+1} source`} value={row.source} onChange={e=>update(row.id,{source:e.target.value})}><option value="upload">Upload File</option><option value="link">Audio Link</option><option value="bundled">Bundled Sound</option></select>
                {row.source==='bundled'?<select aria-label={`Sound ${index+1} bundled audio`} value={row.url||''} onChange={e=>update(row.id,{url:e.target.value})}><option value="">Select Bundled Sound</option>{bundledSpecialSounds.map(sound=><option key={sound.id} value={sound.url}>{sound.name}</option>)}</select>:row.source==='upload'?<><input aria-label={`Sound ${index+1} file`} type="file" accept=".mp3,.wav,.ogg,.m4a,.flac" onChange={e=>{upload(row.id,e.target.files?.[0]);e.target.value='';}}/><small>{row.fileName||'No file selected'} · Maximum 250 KB</small></>:<input aria-label={`Sound ${index+1} link`} type="url" pattern="https://.*" maxLength={2000} placeholder="https://…" value={row.url||''} onChange={e=>update(row.id,{url:e.target.value.trim()})}/>}</div></td>
                <td><div style={{display:'flex',flexWrap:'wrap',gap:8}}><button type="button" className="tm-secondary" onClick={()=>preview(row)}>Play</button><button type="button" className="tm-secondary" onClick={()=>edit({...settings,sounds:settings.sounds.filter(item=>item.id!==row.id)})}>Remove</button></div></td>
            </tr>)}</tbody></table></div>
            {!settings.sounds.length&&<p>No special sounds yet. Normal notification sounds will play until you add and enable a sound.</p>}
            <div className="tm-modal-actions"><button type="button" className="tm-secondary" onClick={()=>edit({...settings,sounds:bundledSpecialSounds.map(row=>({...row}))})}>Restore Bundled Sounds</button><button type="button" className="tm-secondary" onClick={()=>edit({...settings,sounds:[...settings.sounds,{id:crypto.randomUUID(),name:'',enabled:true,source:'upload'}]})}>+ Add Sound</button><button className="tm-primary" type="submit">Save Special Sounds</button></div>
        </fieldset>{message&&<p role="status">{message}</p>}
    </form>;
}
