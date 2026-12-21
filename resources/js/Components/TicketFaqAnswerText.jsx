// Shared plain-text renderer keeps the editor preview and employee answer consistent.
// Blank lines separate paragraphs; numbered lines remain text, never executable HTML.
export default function TicketFaqAnswerText({answer=''}) {
    return <div className="ticket-faq-answer-text">{answer.split(/\n\s*\n/).filter(p=>p.trim()).map((paragraph,index)=><p key={index}>{paragraph}</p>)}</div>;
}
