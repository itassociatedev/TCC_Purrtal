import {Head,Link,useForm} from '@inertiajs/react';
import {useRef,useState} from 'react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import TicketFaqAnswerText from '@/Components/TicketFaqAnswerText';
import '../../../css/ticketing.css';
const blank={category:'',question:'',answer:'',affected_asset:'',ticket_description:'',published:false};
export default function FaqAdmin({faqs,categories}) {
    const [editing,setEditing]=useState(null);
    const [search,setSearch]=useState('');
    const [category,setCategory]=useState('');
    const [status,setStatus]=useState('');
    const [preview,setPreview]=useState(false);
    const [saved,setSaved]=useState(false);
    const editor=useRef(null);
    const questionInput=useRef(null);
    const form=useForm(blank);
    const reset=()=>{setEditing(null);form.setData(blank);form.clearErrors();setPreview(false);};
    const open=f=>{
        setEditing(f?.id||null);setPreview(false);setSaved(false);form.clearErrors();
        // Load publication from the selected record; new questions remain drafts.
        const values=f?Object.fromEntries(Object.keys(blank).map(k=>[k,f[k]??blank[k]])):{...blank};
        form.setData({...values,published:f?.published===true||f?.published===1||f?.published==='1'});
        editor.current?.scrollIntoView({behavior:'auto',block:'start'});
        questionInput.current?.focus({preventScroll:true});
    };
    const submit=e=>{e.preventDefault();setSaved(false);form[editing?'patch':'post'](route(editing?'tickets.faq.update':'tickets.faq.store',editing||undefined),{preserveScroll:true,onSuccess:()=>{reset();setSaved(true);}});};
    const filtered=faqs.filter(f=>(!category||f.category===category)&&(!status||(status==='published')===f.published)&&`${f.question} ${f.answer} ${f.category}`.toLowerCase().includes(search.trim().toLowerCase()));
    const error=key=>form.errors[key]&&<span className="ticket-error" role="alert">{form.errors[key]}</span>;
    return <SidebarLayout activeModule="IT Ticketing Module"><Head title="Manage FAQs"/><main className="ticketing ticket-faq-admin">
        <Link className="ticket-faq-back" href={route('tickets.admin')}>← Admin Dashboard</Link>
        <header className="ticket-faq-page-heading"><div><h1>Manage FAQs</h1><p>Organize help answers and the details carried into a support ticket.</p></div><button className="ticket-primary" onClick={()=>open(null)}>+ Add FAQ</button></header>
        <div className="ticket-faq-summary"><span><strong>{faqs.length}</strong> Total FAQs</span><span><strong>{faqs.filter(f=>f.published).length}</strong> Published</span><span><strong>{faqs.filter(f=>!f.published).length}</strong> Drafts</span></div>
        {saved&&<p className="ticket-faq-save-notice" role="status">FAQ saved successfully.</p>}
        <div className="ticket-faq-manage-layout">
            <section className="ticket-card ticket-faq-library" aria-labelledby="faq-library-title">
                <div className="ticket-faq-section-heading"><h2 id="faq-library-title">Question Library</h2><p>{filtered.length} of {faqs.length} questions</p></div>
                <div className="ticket-faq-library-filters"><label>Search FAQs<input type="search" placeholder="Search questions or answers" value={search} onChange={e=>setSearch(e.target.value)}/></label><div><label>Category<select value={category} onChange={e=>setCategory(e.target.value)}><option value="">All Categories</option>{categories.map(c=><option key={c}>{c}</option>)}</select></label><label>Visibility<select value={status} onChange={e=>setStatus(e.target.value)}><option value="">All FAQs</option><option value="published">Published</option><option value="draft">Drafts</option></select></label></div></div>
                <div className="ticket-faq-library-list">{!filtered.length&&<div className="ticket-faq-empty"><h3>No matching questions</h3><p>Try a different search or add a new FAQ.</p><button className="ticket-secondary" onClick={()=>{setSearch('');setCategory('');setStatus('');}}>Clear Filters</button></div>}{filtered.map(f=><button type="button" className={`ticket-faq-library-item ${editing===f.id?'is-selected':''}`} aria-pressed={editing===f.id} key={f.id} onClick={()=>open(f)}><span className="ticket-faq-item-meta"><span>{f.category}</span><span className={`ticket-faq-badge ${f.published?'published':'draft'}`}>{f.published?'Published':'Draft'}</span></span><strong>{f.question}</strong><span className="ticket-faq-excerpt">{f.answer}</span><span className="ticket-faq-edit-hint">Edit FAQ →</span></button>)}</div>
            </section>
            <section ref={editor} className="ticket-card ticket-faq-editor" aria-labelledby="faq-editor-title">
                <div className="ticket-faq-section-heading"><h2 id="faq-editor-title">{editing?'Edit FAQ':'New FAQ'}</h2><p>{editing?'Update the answer, visibility or ticket details.':'Create a question employees can find in IT Help.'}</p></div>
                <form onSubmit={submit}>
                    <fieldset><legend>Question and Answer</legend>
                        <label>Question<input ref={questionInput} required maxLength={255} value={form.data.question} onChange={e=>form.setData('question',e.target.value)}/>{error('question')}</label>
                        <label>Category<select required value={form.data.category} onChange={e=>form.setData('category',e.target.value)}><option value="">Select Category</option>{categories.map(c=><option key={c}>{c}</option>)}</select>{error('category')}</label>
                        <label>Answer<textarea required rows={10} maxLength={20000} value={form.data.answer} onChange={e=>form.setData('answer',e.target.value)}/><small>Write short paragraphs. Put each numbered step on a new line and leave a blank line between sections.</small>{error('answer')}</label>
                        <button className="ticket-secondary" type="button" aria-expanded={preview} onClick={()=>setPreview(!preview)}>{preview?'Hide Preview':'Preview Answer'}</button>
                        {preview&&<section className="ticket-faq-preview" aria-label="Answer preview"><h3>{form.data.question||'Your question'}</h3>{form.data.answer?<TicketFaqAnswerText answer={form.data.answer}/>:<p>Your answer will appear here.</p>}</section>}
                    </fieldset>
                    <fieldset><legend>Ticket Prefill <span>Optional</span></legend><p>Used when an employee clicks “Still not working?”. The question and category are carried over automatically.</p>
                        <label>Affected Equipment or Service<input maxLength={255} value={form.data.affected_asset} onChange={e=>form.setData('affected_asset',e.target.value)}/>{error('affected_asset')}</label>
                        <label>Starting Ticket Description<textarea rows={3} maxLength={10000} value={form.data.ticket_description} onChange={e=>form.setData('ticket_description',e.target.value)}/><small>Leave blank to use a reference to this FAQ. Employees can edit the description before submitting.</small>{error('ticket_description')}</label>
                    </fieldset>
                    <div className="ticket-faq-visibility"><label className="ticket-faq-publish"><input type="checkbox" checked={Boolean(form.data.published)} onChange={e=>form.setData('published',e.target.checked)}/><strong>Publish This FAQ</strong></label><p>{form.data.published?'Visible to employees in IT Help.':'Saved as a draft, hidden from employees.'}</p>{error('published')}</div>
                    <footer className="ticket-faq-editor-actions"><button className="ticket-primary" disabled={form.processing}>{form.processing?'Saving…':'Save FAQ'}</button><button type="button" className="ticket-secondary" disabled={form.processing} onClick={()=>{reset();setSaved(false);}}>Cancel</button></footer>
                </form>
            </section>
        </div></main></SidebarLayout>;
}
