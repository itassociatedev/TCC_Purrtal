import test,{after} from 'node:test';
import assert from 'node:assert/strict';
import {build} from 'esbuild';
import {writeFileSync,unlinkSync} from 'node:fs';
import path from 'node:path';
import {pathToFileURL} from 'node:url';
import React from 'react';
import {renderToStaticMarkup} from 'react-dom/server';
const state={editing:null,input:{},requests:[],confirm:false};
globalThis.__faqTest=state;
const originalRoute=globalThis.route,originalWindow=globalThis.window;
globalThis.route=(name,id)=>`${name}/${id??''}`;
globalThis.window={confirm:()=>state.confirm};
const bundle=path.resolve(`tests/.faq-ui-${process.pid}.mjs`);
const output=await build({stdin:{contents:"export {default as FaqAdmin} from './resources/js/Pages/Tickets/FaqAdmin.jsx';export {EditRequest} from './resources/js/Pages/Tickets/FaqApprovals.jsx';export {default as TicketFaqTroubleshooting} from './resources/js/Components/TicketFaqTroubleshooting.jsx';export {ticketSidebarNavigation} from './resources/js/Components/ticketSidebarNavigation.jsx';export {ticketFaqNavigation} from './resources/js/Components/ticketFaqNavigation.mjs';",resolveDir:process.cwd(),loader:'jsx'},bundle:true,jsx:'automatic',write:false,format:'esm',platform:'node',packages:'external',plugins:[{name:'faq-test-stubs',setup(b){
    b.onResolve({filter:/\.css$/},()=>({path:'css',namespace:'stub'}));
    b.onResolve({filter:/^@\/Layouts\/SidebarLayout$/},()=>({path:'layout',namespace:'stub'}));
    b.onResolve({filter:/^@inertiajs\/react$/},()=>({path:'inertia',namespace:'stub'}));
    b.onResolve({filter:/^react$/},args=>args.importer.endsWith('TicketFaqTroubleshooting.jsx')?{path:'checklist-react',namespace:'stub'}:args.importer.endsWith('FaqAdmin.jsx')?{path:'faq-react',namespace:'stub'}:{path:'react',external:true});
    b.onLoad({filter:/.*/,namespace:'stub'},args=>({loader:'js',contents:args.path==='css'?'':args.path==='layout'?'export default function Layout(){return null;}':args.path==='checklist-react'?`
        export function useState(initial){const state=globalThis.__faqTest;return [state.progress??initial,update=>{state.progress=typeof update==='function'?update(state.progress??initial):update;}];}
    `:args.path==='faq-react'?`
        import React from 'react';export const useRef=React.useRef;
        export function useState(initial){return React.useState(initial===null?(globalThis.__faqTest.hookIndex++===0?globalThis.__faqTest.editing:globalThis.__faqTest.removing??null):initial);}
    `:`
        export const Head=()=>null,Link=()=>null,router={get(){}};
        export function useForm(initial){let transform=x=>x;const state=globalThis.__faqTest;
            const form={data:{...initial,...state.input},errors:{},processing:false,clearErrors(){},setError(k,v){this.errors[k]=v;},setData(){},transform(fn){transform=fn;}};
            for(const method of ['post','patch','delete'])form[method]=(url,options)=>state.requests.push({method,url,data:transform(form.data),options});return form;
        }
    `}));
}}],alias:{'@':path.resolve('resources/js')}});
writeFileSync(bundle,output.outputFiles[0].text);
const {FaqAdmin,EditRequest,TicketFaqTroubleshooting,ticketSidebarNavigation,ticketFaqNavigation}=await import(pathToFileURL(bundle).href);
after(()=>{unlinkSync(bundle);globalThis.route=originalRoute;globalThis.window=originalWindow;delete globalThis.__faqTest;});
function capture(Component,props){state.hookIndex=0;let tree;function Harness(){tree=Component(props);return React.createElement('div');}renderToStaticMarkup(React.createElement(Harness));return tree;}
function nodes(tree,match){if(!tree||typeof tree!=='object')return [];if(Array.isArray(tree))return tree.flatMap(item=>nodes(item,match));return [...(match(tree)?[tree]:[]),...nodes(tree.props?.children,match)];}
const faq={id:3,version:4,category:'Hardware',question:'Monitor blank?',answer:'Check power',published:true};

test('FAQ members submit content only; supervisors delete only after confirmation',()=>{
    state.editing=faq.id;state.input={...faq,answer:'New answer',checklist_enabled:true,troubleshooting_steps:[' Check power. ','',' Try another cable. ']};state.requests=[];
    let tree=capture(FaqAdmin,{faqs:[faq],categories:['Hardware'],canPublish:false});
    assert.equal(nodes(tree,node=>node.type==='input'&&node.props.type==='checkbox').length,1);
    assert.equal(nodes(tree,node=>node.type==='button'&&node.props.onClick?.name==='remove').length,0);
    nodes(tree,node=>node.type==='form')[0].props.onSubmit({preventDefault(){}});
    assert.equal(state.requests[0].method,'patch');assert.equal(state.requests[0].url,'tickets.faq.update/3');
    assert.equal(state.requests[0].data.answer,'New answer');assert.equal(state.requests[0].data.version,4);
    assert.ok(!Object.hasOwn(state.requests[0].data,'published'));
    assert.deepEqual(state.requests[0].data.troubleshooting_steps,['Check power.','Try another cable.']);
    state.requests=[];tree=capture(FaqAdmin,{faqs:[faq],categories:['Hardware'],canPublish:true});
    const remove=nodes(tree,node=>node.type==='button'&&node.props.onClick?.name==='remove')[0];assert.ok(remove);
    remove.props.onClick();assert.equal(state.requests.length,0,'Opening confirmation does not delete');
    state.removing=faq;tree=capture(FaqAdmin,{faqs:[faq],categories:['Hardware'],canPublish:true});
    const dialog=nodes(tree,node=>node.props?.kind==='FAQ')[0];assert.ok(dialog.props.show);
    dialog.props.onCancel();assert.equal(state.requests.length,0,'Cancelling does not delete');
    dialog.props.onConfirm();assert.deepEqual(state.requests[0].data,{version:4});assert.equal(state.requests[0].method,'delete');state.removing=null;
});

test('FAQ approval sends the decision without a publishing flag; rejection needs a note',()=>{
    const edit={id:8,status:'pending',created_at:'2026-12-17T02:00:00Z',faq,original:faq,proposed:{...faq,answer:'Proposed answer'},author:{name:'IT Member'}};
    state.requests=[];state.input={note:''};let tree=capture(EditRequest,{edit});
    const buttons=nodes(tree,node=>node.type==='button');buttons[1].props.onClick();assert.equal(state.requests.length,0);
    buttons[0].props.onClick();assert.deepEqual(state.requests[0].data,{note:'',decision:'approve'});
    state.requests=[];state.input={note:'Verify these instructions first.'};tree=capture(EditRequest,{edit});
    nodes(tree,node=>node.type==='button')[1].props.onClick();assert.deepEqual(state.requests[0].data,{note:'Verify these instructions first.',decision:'reject'});
});


test('FAQ ticket button unlocks only after all checklist steps, re-locks on uncheck, and resets for new guidance',()=>{
    const configured={...faq,checklist_enabled:true,troubleshooting_steps:['Check power.','Check the cable.']};
    state.progress=null;
    const render=record=>capture(TicketFaqTroubleshooting,{faq:record});
    const boxes=tree=>nodes(tree,node=>node.type==='input'&&node.props.type==='checkbox');
    const locked=tree=>nodes(tree,node=>node.type==='button'&&node.props.disabled).length===1;
    let tree=render(configured);assert.ok(locked(tree));assert.equal(nodes(tree,node=>Boolean(node.props?.href)).length,0);
    boxes(tree)[0].props.onChange();tree=render(configured);assert.ok(locked(tree));assert.equal(boxes(tree)[0].props.checked,true);
    boxes(tree)[1].props.onChange();tree=render(configured);assert.equal(locked(tree),false);assert.equal(nodes(tree,node=>Boolean(node.props?.href)).length,1);
    boxes(tree)[0].props.onChange();tree=render(configured);assert.ok(locked(tree));
    tree=render({...configured,version:5});assert.ok(locked(tree));assert.ok(boxes(tree).every(box=>!box.props.checked));
    tree=render({...configured,id:99});assert.ok(locked(tree));assert.ok(boxes(tree).every(box=>!box.props.checked));
    tree=render({...configured,troubleshooting_steps:['Different step.']});assert.ok(locked(tree));
    tree=render({...configured,checklist_enabled:false});assert.equal(locked(tree),false);assert.equal(boxes(tree).length,0);
});


test('FAQ sidebars preserve ticket links, pending revisions, ordering and real SVG icons',()=>{
    const member=ticketSidebarNavigation({role:'member',active:'dashboard'});
    const faqLinks=ticketFaqNavigation(false,'tickets.faq.admin');
    assert.deepEqual(faqLinks.map(link=>link.label),member.map(link=>link.label));
    assert.deepEqual(faqLinks.map(link=>link.label),['Dashboard','Create Ticket','Assigned To Me','Pending Revisions','All Tickets','Manage FAQs']);
    assert.ok(faqLinks.find(link=>link.label==='Pending Revisions').href.startsWith('tickets.revisions'));
    for(const link of faqLinks){const markup=renderToStaticMarkup(React.createElement(link.icon));assert.match(markup,/<svg/);assert.match(markup,/<path d="[^"]+"/);}
    assert.equal(faqLinks.filter(link=>link.active).length,1);assert.equal(faqLinks.find(link=>link.active).label,'Manage FAQs');
    const supervisor=ticketFaqNavigation(true,'tickets.faq.approvals');
    assert.deepEqual(supervisor.map(link=>link.label),ticketSidebarNavigation({role:'leader'}).map(link=>link.label));
    assert.ok(supervisor.some(link=>link.label==='Leaderboard'));assert.ok(supervisor.some(link=>link.label==='Admin'));
    assert.equal(supervisor.find(link=>link.active).label,'Admin');
    assert.ok(!supervisor.some(link=>link.label==='Manage FAQs'));
    assert.ok(!supervisor.some(link=>link.label==='FAQ Edit Approvals'));
    assert.ok(!faqLinks.some(link=>['Admin','Leaderboard','FAQ Edit Approvals'].includes(link.label)));
    const employee=ticketSidebarNavigation({role:'employee'});assert.deepEqual(employee.map(link=>link.label),['Dashboard','Create Ticket','All My Tickets']);
    assert.ok(ticketSidebarNavigation({role:'employee',canViewLeaderboard:true}).some(link=>link.label==='Leaderboard'));
    state.editing=null;state.input={};const tree=capture(FaqAdmin,{faqs:[faq],categories:['Hardware'],canPublish:false});
    assert.deepEqual(tree.props.sidebarLinks.map(link=>link.label),faqLinks.map(link=>link.label));
});
