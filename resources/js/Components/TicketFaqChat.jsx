import {useState} from 'react';
import {Link} from '@inertiajs/react';
export default function TicketFaqChat({questions=[]}) {
    const [open,setOpen]=useState(false);
    const [category,setCategory]=useState(null);
    const categories=[...new Set(questions.map(q=>q.category))];
    return <aside className="ticket-faq-chat" aria-label="IT Help">
        {open&&<section className="ticket-faq-window" aria-label="Frequently Asked Questions">
            <header><strong>IT Help</strong><button type="button" onClick={()=>setOpen(false)} aria-label="Close IT Help">×</button></header>
            <div className="ticket-faq-options">
                {category&&<button type="button" onClick={()=>setCategory(null)}>← Back to Categories</button>}
                <p>{category?`Questions about ${category}`:'What do you need help with?'}</p>
                {!categories.length&&<p>No FAQs are available yet. You can still create a ticket.</p>}
                {category?questions.filter(q=>q.category===category).map(q=><Link key={q.id} href={route('tickets.faq.show',q.id)}>{q.question}</Link>):categories.map(c=><button type="button" key={c} onClick={()=>setCategory(c)}>{c}</button>)}
            </div>
            <footer><span>Cannot find your concern?</span><Link className="ticket-primary" href={route('tickets.create')}>Create Ticket</Link></footer>
        </section>}
        <button type="button" className="ticket-primary" aria-expanded={open} onClick={()=>setOpen(!open)}>{open?'Close Help':'Need IT Help?'}</button>
    </aside>;
}
