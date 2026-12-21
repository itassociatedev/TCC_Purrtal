import {useState} from 'react';
import {Link} from '@inertiajs/react';

// Completion belongs to this exact FAQ version; it is never reused for different guidance.
export const faqChecklistSignature=faq=>JSON.stringify([faq.id,faq.version,faq.checklist_enabled,faq.troubleshooting_steps||[]]);
export default function TicketFaqTroubleshooting({faq}) {
    const steps=faq.troubleshooting_steps||[];
    const signature=faqChecklistSignature(faq);
    const [progress,setProgress]=useState({signature,checked:[]});
    const checked=progress.signature===signature?progress.checked:[];
    const complete=!faq.checklist_enabled||(steps.length>0&&steps.every((_,index)=>checked.includes(index)));
    const toggle=index=>setProgress(previous=>{
        const selected=previous.signature===signature?previous.checked:[];
        return {signature,checked:selected.includes(index)?selected.filter(value=>value!==index):[...selected,index]};
    });
    return <>
        {faq.checklist_enabled&&<section className="ticket-faq-checklist" aria-labelledby="faq-checklist-title"><h2 id="faq-checklist-title">Troubleshooting Checklist</h2><p>Try each step, then check it off. Complete all steps to unlock the ticket button below.</p>
            <div className="ticket-faq-checklist-progress" aria-live="polite">{checked.length} of {steps.length} steps completed</div>
            <ol>{steps.map((step,index)=><li key={index}><label><input type="checkbox" checked={checked.includes(index)} onChange={()=>toggle(index)}/><span>{step}</span></label></li>)}</ol>
        </section>}
        <footer className="ticket-faq-support"><div><h2>Still not working?</h2><p id="faq-ticket-checklist-hint">{complete?'Create a support ticket with this issue already filled in. You can review and add details before sending.':'Complete the troubleshooting checklist above to unlock this button.'}</p></div>
            {complete?<Link className="ticket-primary" href={route('tickets.create',{faq:faq.id})}>Still not working? Create Ticket →</Link>:<button className="ticket-primary" type="button" disabled aria-describedby="faq-ticket-checklist-hint">Still not working? Create Ticket →</button>}
        </footer>
    </>;
}
