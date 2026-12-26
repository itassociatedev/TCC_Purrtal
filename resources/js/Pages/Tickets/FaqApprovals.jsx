import {Head,Link,router,useForm} from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import TicketFaqAnswerText from '@/Components/TicketFaqAnswerText';
import {ticketFaqNavigation} from '@/Components/ticketFaqNavigation.mjs';
import '../../../css/ticketing.css';
const displayValue=(record,key)=>key==='checklist_enabled'?(record[key]?'Enabled':'Disabled'):key==='troubleshooting_steps'?(record[key]||[]).map((step,index)=>`${index+1}. ${step}`).join('\n'):record[key]||'—';
const fields=[['checklist_enabled','Troubleshooting Checklist'],['troubleshooting_steps','Troubleshooting Steps'],['category','Category'],['question','Question'],['answer','Answer'],['affected_asset','Affected Equipment or Service'],['ticket_description','Ticket Prefill Description']];

export function EditRequest({edit}) {
    const form=useForm({note:''});
    const decide=decision=>{
        form.clearErrors();
        if (decision==='reject'&&!form.data.note.trim()) {form.setError('note','Explain why this edit needs to be rejected.');return;}
        form.transform(data=>({...data,decision}));
        form.patch(route('tickets.faq.review',edit.id),{preserveScroll:true});
    };
    const current=edit.request_type==='create'?{}:edit.faq||edit.original;
    return <article className="ticket-card ticket-faq-review-card">
        <header><div><h2>{edit.request_type==='create'?'New FAQ: ':''}{edit.proposed.question}</h2><p>Requested by {edit.author?.name||'Former employee'} · {new Date(edit.created_at).toLocaleString('en-PH')}</p></div><span className="ticket-faq-badge">{edit.request_type==='create'?'New FAQ':'FAQ Edit'} · {edit.status}</span></header>
        <p className="ticket-faq-review-notice">{edit.request_type==='create'?'New FAQ request. Approval creates an unpublished draft; publish it from Manage FAQs.':edit.faq?.deleted_at?'This FAQ has been deleted.':`Currently ${edit.faq?.published?'published':'a draft'}. Approving content does not change publication.`}</p>
        <div className="ticket-faq-comparison"><div className="ticket-faq-comparison-heading">Current FAQ</div><div className="ticket-faq-comparison-heading">Proposed Edit</div>
            {fields.map(([key,label])=><div className="ticket-faq-comparison-row" key={key}><section><h3>{label}</h3><TicketFaqAnswerText answer={displayValue(current,key)}/></section><section className={displayValue(current,key)!==displayValue(edit.proposed,key)?'is-changed':''}><h3>{label}{displayValue(current,key)!==displayValue(edit.proposed,key)?' · Changed':''}</h3><TicketFaqAnswerText answer={displayValue(edit.proposed,key)}/></section></div>)}
        </div>
        {edit.status==='pending'?<form onSubmit={e=>e.preventDefault()} className="ticket-faq-review-actions"><label>Review Note (Required To Reject)<textarea rows={3} maxLength={5000} value={form.data.note} onChange={e=>form.setData('note',e.target.value)}/></label>{Object.values(form.errors).map((message,index)=><p className="ticket-error" role="alert" key={index}>{message}</p>)}<div><button type="button" className="ticket-primary" disabled={form.processing} onClick={()=>decide('approve')}>Approve Request</button><button type="button" className="ticket-secondary" disabled={form.processing} onClick={()=>decide('reject')}>Reject Request</button></div></form>:<footer><p>{edit.review_note||'No review note.'}</p><small>{edit.reviewer?.name||'Supervisor'}{edit.reviewed_at?` · ${new Date(edit.reviewed_at).toLocaleString('en-PH')}`:''}</small></footer>}
    </article>;
}
export default function FaqApprovals({requests,status}) {
    return <SidebarLayout activeModule="IT Ticketing Module" sidebarLinks={ticketFaqNavigation(true,'tickets.faq.approvals')}><Head title="FAQ Approvals"/><main className="ticketing ticket-faq-admin">
        <Link className="ticket-secondary ticket-faq-back" href={route('tickets.faq.admin')}>← Back To Manage FAQs</Link>
        <header className="ticket-faq-page-heading"><div><h1>FAQ Approvals</h1><p>Review new FAQ submissions and proposed edits in one queue.</p></div><label>Request Status<select value={status} onChange={e=>router.get(route('tickets.faq.approvals'),{status:e.target.value},{preserveScroll:true})}>{['pending','approved','rejected','superseded','all'].map(value=><option key={value} value={value}>{value[0].toUpperCase()+value.slice(1)}</option>)}</select></label></header>
        <div className="ticket-faq-review-list">{requests.data.length?requests.data.map(edit=><EditRequest key={`${edit.id}-${edit.status}`} edit={edit}/>):<section className="ticket-card ticket-faq-empty"><h2>No {status==='all'?'':status} edit requests</h2></section>}</div>
        <nav className="ticket-faq-pagination" aria-label="Approval pages">{requests.prev_page_url&&<Link className="ticket-secondary" href={requests.prev_page_url}>Previous</Link>}<span>Page {requests.current_page} of {requests.last_page}</span>{requests.next_page_url&&<Link className="ticket-secondary" href={requests.next_page_url}>Next</Link>}</nav>
    </main></SidebarLayout>;
}
