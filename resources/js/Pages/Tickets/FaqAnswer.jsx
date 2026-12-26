import {useEffect,useState} from 'react';
import {Head,Link,usePage} from '@inertiajs/react';
import {ticketSidebarNavigation} from '@/Components/ticketSidebarNavigation.jsx';
import SidebarLayout from '@/Layouts/SidebarLayout';
import TicketFaqChat from '@/Components/TicketFaqChat';
import TicketFaqTroubleshooting from '@/Components/TicketFaqTroubleshooting';
import TicketFaqAnswerText from '@/Components/TicketFaqAnswerText';
import '../../../css/ticketing.css';
export default function FaqAnswer({faq,questions,canViewLeaderboard=false}) {
    const role=usePage().props.auth?.user?.ticketing_role||'employee';
    const [showQuestions,setShowQuestions]=useState(false);
    useEffect(()=>setShowQuestions(false),[faq.id]);
    const related=questions.filter(q=>q.category===faq.category&&q.id!==faq.id);
    return <SidebarLayout activeModule="IT Ticketing Module" sidebarLinks={ticketSidebarNavigation({role,canViewLeaderboard})}><Head title={faq.question}/>
        <main className="ticketing ticket-faq-reader">
            <nav className="ticket-faq-reader-nav" aria-label="FAQ navigation"><Link className="ticket-faq-back" href={route('tickets.dashboard')}>← Dashboard</Link><button className="ticket-secondary" type="button" aria-expanded={showQuestions} aria-controls="faq-category-questions" onClick={()=>setShowQuestions(!showQuestions)}>← {faq.category} Questions</button></nav>
            {showQuestions&&<nav id="faq-category-questions" className="ticket-card ticket-faq-related" aria-label={`${faq.category} questions`}><h2>More {faq.category} Questions</h2>{related.length?related.map(q=><Link key={q.id} href={route('tickets.faq.show',q.id)}>{q.question}<span aria-hidden="true">→</span></Link>):<p>No other questions in this category yet.</p>}</nav>}
            <article className="ticket-card ticket-faq-reader-card"><header><span className="ticket-faq-category-label">{faq.category}</span><h1>{faq.question}</h1></header>
                <section className="ticket-faq-reader-body" aria-label="FAQ answer"><TicketFaqAnswerText answer={faq.answer}/></section>
                <TicketFaqTroubleshooting faq={faq}/>
            </article>
            <TicketFaqChat questions={questions}/>
        </main></SidebarLayout>;
}
