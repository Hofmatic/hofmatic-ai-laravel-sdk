import { useEffect, useRef, useState, type ButtonHTMLAttributes } from 'react';
import { createRoot } from 'react-dom/client';
import { ChatInput, History, Message } from './index';
import './chat.css';

const paths = {
    panel: 'M3 5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z M9 3v18',
    edit: 'M12 5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7 M10 14l1-4L19 2l3 3-8 8z',
    search: 'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0 M15 15l6 6',
    wallet: 'M2 6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z M2 9h20M6 15h4',
    close: 'M6 6l12 12M6 18L18 6', send: 'M12 20V4m-7 7 7-7 7 7', stop: 'M6 6h12v12H6z',
    expand: 'M14 3h7v7m0-7-7 7M3 14v7h7m-7 0 7-7', restore: 'M21 10h-7V3m0 7 7-7M3 14h7v7m0-7-7 7',
    chat: 'M4 16a9 9 0 1 1 7 5H3l2-4 M8 10h8m-8 4h5',
    sparkle: 'M10 3c1.5 7 2 8 9 9-7 1-7.5 2-9 9-1.5-7-2-8-9-9 7-1 7.5-2 9-9zM19 2v5m-2.5-2.5h5',
    attach: 'm19 12-8 8a5.7 5.7 0 0 1-8-8l9-9a4 4 0 0 1 6 6l-9 9a2 2 0 0 1-3-3l8-8',
};
function Icon({ name }: { name: keyof typeof paths }) {
    return <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={paths[name]}/></svg>;
}
function Button({ label, icon, ...attrs }: ButtonHTMLAttributes<HTMLButtonElement> & {label: string; icon: keyof typeof paths}) {
    return <button type="button" className="hfc-icon" title={label} aria-label={label} {...attrs}><Icon name={icon}/></button>;
}

type Review = {
    label: string;
    detail?: string;
    all?: boolean;
    changes?: Array<{id: string; label: string; before: string; after: string}>;
    choices: Array<{id: string; label: string; requires_selection?: boolean}>;
};
type State = {
    history: Array<{id: string; title: string; updated_at?: string}>;
    permissions: {balance: boolean; upload: boolean; decide: boolean};
    thread: null | {
        id: string; title: string; revision: number; status: string; actions: string[];
        messages: Array<{role: 'user' | 'assistant'; text: string; files?: string[]}>;
        progress?: string; decision?: Review;
    };
};
type Fields = Record<string, string | number | null | undefined | string[]>;
const statusText: Record<string,string> = {
    queued: 'Je vraag staat klaar', running: 'Bezig met je vraag', waiting_for_tool: 'Gegevens ophalen',
    waiting_for_input: 'Wacht op je antwoord', waiting_for_review: 'Wacht op je beoordeling',
    paused_budget: 'Gepauzeerd wegens onvoldoende tegoed', reconciling: 'De voortgang moet worden gecontroleerd',
    failed: 'De opdracht is niet gelukt. Je kunt opnieuw een vraag stellen.', cancelled: 'Gestopt',
};
const errors: Record<number,string> = { 401: 'Log opnieuw in om verder te gaan.', 403: 'Je hebt hier geen toegang meer toe.',
    404: 'Dit gesprek is niet meer beschikbaar.', 409: 'De opdracht is intussen gewijzigd. Vernieuw het gesprek.',
    410: 'Dit antwoord is verlopen.', 419: 'Je sessie is verlopen. Vernieuw de pagina.',
    422: 'Controleer je bericht en eventuele bijlagen.', 429: 'Het is druk. Probeer het over even opnieuw.' };

async function post(host: HTMLElement, fields: Fields, files: File[] = [], signal?: AbortSignal) {
    const body = new FormData();
    for (const [key, value] of Object.entries(fields)) {
        if (value == null) continue;
        if (Array.isArray(value)) value.forEach(v => body.append(key+'[]', v));
        else body.append(key, String(value));
    }
    files.forEach(file => body.append('files[]', file));
    const response = await fetch(host.dataset.endpoint!, {method: 'POST', credentials: 'same-origin', signal,
        headers: {Accept: 'application/json', 'X-CSRF-TOKEN': host.dataset.csrf!}, body});
    if (response.status === 428) throw new RegistrationRequired((await response.json()).message);
    if (!response.ok) throw response.status;
    return response.json();
}

class RegistrationRequired extends Error {}

function Decision({ decision, busy, onDecide }: {decision: Review; busy: boolean; onDecide: (id: string, selection: string[]) => void}) {
    const [selected, set] = useState<string[]>([]);
    const rows = decision.changes ?? [];
    return <section className="hfc-decision"><strong>{decision.label}</strong>
        {decision.detail && <div className="hfc-detail">{decision.detail}</div>}
        {rows.map(row => <label key={row.id}>{!decision.all && <input type="checkbox" checked={selected.includes(row.id)} disabled={busy}
            onChange={event => set(event.target.checked ? [...selected, row.id] : selected.filter(id => id !== row.id))}/>}
            <span>{row.label}<del>{row.before}</del><ins>{row.after}</ins></span></label>)}
        {decision.choices.map(choice => <button key={choice.id} disabled={busy || (choice.requires_selection && !selected.length)}
            onClick={() => onDecide(choice.id, selected)} type="button">{choice.label}</button>)}
    </section>;
}
function Chat({ host }: {host: HTMLElement}) {
    const { hofmaticChat: mode = 'embedded', name } = host.dataset;
    const overlay = ['sidebar','floating'].includes(mode);
    const [open, show] = useState(!overlay);
    const [expanded, expand] = useState(false);
    const [historyOpen, historyToggle] = useState(mode === 'page' && window.innerWidth >= 820);
    const [narrow, resize] = useState(false);
    const [search, find] = useState('');
    const [state, update] = useState<State | null>(null);
    const [balance, showBalance] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, problem] = useState('');
    const [text, edit] = useState('');
    const [files, attach] = useState<File[]>([]);
    const [pending, setPending] = useState('');
    const shell = useRef<HTMLDivElement>(null);
    const entry = useRef<HTMLTextAreaElement>(null);
    const file = useRef<HTMLInputElement>(null);
    const feed = useRef<HTMLDivElement>(null);
    const follow = useRef(true);
    const inFlight = useRef<AbortController | null>(null);
    const retry = useRef<{fingerprint: string; id: string} | null>(null);
    const thread = state?.thread;
    const messages = thread?.messages ?? [];
    const active = thread && !['completed','failed','cancelled'].includes(thread.status);
    const polling = ['running','queued','waiting_for_tool'].includes(thread?.status ?? '');
    const actions = thread?.actions ?? [];
    const steering = active && actions.includes('steer');
    const unlock = !active || steering;
    const dirty = Boolean(text.trim() || files.length);
    const canSend = state && dirty && unlock && !busy;
    const canUpload = state?.permissions.upload && unlock;
    const historyOnly = narrow && historyOpen;

    function clearDraft() {
        edit(''); attach([]); retry.current = null;
    }
    async function run(action: string, extra: Fields = {}, preserveDraft = false) {
        if (inFlight.current && (busy || action === 'refresh')) return;
        // A background poll must never swallow a click or replace a newer reply.
        inFlight.current?.abort();
        const request = inFlight.current = new AbortController();
        const sending = action === 'send' || action === 'steer';
        const question = text.trim() || (files.length ? 'Bekijk de bijlagen.' : '');
        const cmd: Fields = {action, id: thread?.id, revision: thread?.revision, ...extra};
        if (action === 'open' && cmd.id == null) find('');
        if (!['open','refresh'].includes(action)) {
            const fingerprint = JSON.stringify([cmd, question]);
            if (retry.current?.fingerprint !== fingerprint) retry.current = {fingerprint, id: crypto.randomUUID()};
            cmd.request_id = retry.current.id;
        }
        if (action !== 'refresh') setBusy(true);
        if (sending) setPending(question);
        problem('');
        try {
            const data: State = await post(host, sending ? {...cmd, message: question} : cmd, sending ? files : [], request.signal);
            if (request.signal.aborted) return;
            if ((action === 'open' && !preserveDraft) || sending) {
                clearDraft(); follow.current = true;
                if (narrow) historyToggle(false);
            }
            if (!data.permissions.balance) showBalance(null);
            update(data);
            if (action !== 'refresh' && !preserveDraft) retry.current = null;
        } catch (err) {
            if (request.signal.aborted) return;
            const status = Number(err);
            if ([401,403,419].includes(status)) { update(null); showBalance(null); clearDraft(); }
            if (status === 404 || status === 410) update(prev => prev && {...prev,thread:null});
            problem(err instanceof RegistrationRequired ? err.message : errors[status] || 'De verbinding is onderbroken. Probeer het opnieuw.');
        } finally {
            if (request.signal.aborted) return;
            inFlight.current = null; setBusy(false); setPending('');
            if (action !== 'refresh') requestAnimationFrame(() => entry.current?.focus({preventScroll:true}));
        }
    }
    async function getBalance() {
        if (balance) return showBalance(null);
        showBalance('Tegoed ophalen…');
        try {
            const b = await post(host, {action:'balance'});
            const format = new Intl.NumberFormat('nl-NL',{maximumFractionDigits:1});
            showBalance(format.format(b.percentage)+'% over deze week · '+format.format(b.tokens)+' extra tokens');
        } catch (status) { showBalance(errors[Number(status)] || 'Tegoed tijdelijk niet beschikbaar.'); }
    }
    useEffect(() => {
        if (!open) return;
        const observer = new ResizeObserver(([change]) => {
            const small = change.contentRect.width < 760;
            resize(small);
            if (small) historyToggle(false);
        });
        observer.observe(shell.current!);
        void run('open', {id:thread?.id}, true);
        return () => observer.disconnect();
    }, [open]);
    useEffect(() => {
        if (!open || !polling || busy || error) return;
        const timer = setTimeout(() => void run('refresh'), 1400);
        return () => clearTimeout(timer);
    }, [state, open, busy, error]);
    useEffect(() => {
        if (follow.current && feed.current) feed.current.scrollTop = feed.current.scrollHeight;
    }, [messages.length, thread?.id, thread?.status, open, pending, historyOnly]);
    function add(list: FileList) {
        if (!canUpload || busy || !list.length) return;
        const next = [...files, ...Array.from(list)];
        if (next.length > 10 || next.some(f => f.size > 10485760)) return problem('Kies maximaal 10 bestanden van elk maximaal 10 MB.');
        problem(''); retry.current = null; attach(next);
    }
    const select = (id: string | null) => {
        if (dirty && !window.confirm('Je hebt nog een concept. Wil je het verwijderen en wisselen?')) return;
        void run('open', {id});
    };
    if (!open) return <button type="button" className="hfc-launch" onClick={() => show(true)}><Icon name="chat"/>{name}</button>;
    const compose = <form className="hfc-compose" onSubmit={event => {event.preventDefault(); if (canSend) void run(steering ? 'steer' : 'send');}}>
        {files.length > 0 && <div className="hfc-files">{files.map((f,i) => <button key={i} type="button" disabled={busy}
            onClick={() => { attach(files.filter((_, n) => n !== i)); retry.current = null; }}>{f.name} ×</button>)}</div>}
        <div className="hfc-row">
            {canUpload && <><input type="file" ref={file} hidden multiple onChange={e => {if (e.currentTarget.files) add(e.currentTarget.files);e.currentTarget.value='';}}/>
                <Button label="Bestanden toevoegen" icon="attach" disabled={busy} onClick={() => file.current?.click()}/></>}
            <ChatInput value={pending ? '' : text} ref={entry} onText={edit} aria-label="Je bericht" maxLength={16000}
                disabled={!state || busy || !unlock} placeholder={!unlock ? 'Bezig met je vraag…' : 'Schrijf een bericht…'}
                onPaste={e => { if (canUpload && e.clipboardData.files.length) {e.preventDefault(); add(e.clipboardData.files);} }}
                onSend={e => e.currentTarget.form?.requestSubmit()}/>
            {actions.includes('cancel') && active && !(steering && dirty) ?
                <Button label="Stoppen" icon="stop" disabled={busy} onClick={() => run('cancel')}/> :
                <Button type="submit" label={steering && dirty ? 'Bijsturen' : 'Versturen'} icon="send" disabled={!canSend}/>}
        </div>
    </form>;
    return <div ref={shell} className={'hfc-shell hfc-'+(expanded ? 'full' : mode)}
        onKeyDown={e => { if (e.key === 'Escape') { if (balance) showBalance(null); else if (historyOnly) historyToggle(false); else if (expanded) expand(false); else if (overlay) show(false); } }}
        onDragOver={e => {if (canUpload) e.preventDefault();}} onDrop={e => {e.preventDefault();add(e.dataTransfer.files);}}>
        {historyOpen && <aside aria-label="Bewaarde gesprekken" className="hfc-rail">
            <div className="hfc-brand"><Icon name="chat"/>{name}<Button icon="panel" label="Gesprekkenlijst inklappen" onClick={() => historyToggle(false)}/></div>
            <button type="button" className="hfc-new" disabled={busy} onClick={() => select(null)}><Icon name="edit"/>Nieuw gesprek</button>
            <label className="hfc-search"><Icon name="search"/><input type="search" aria-label="Gesprekken zoeken" placeholder="Gesprekken zoeken" value={search} onChange={e => find(e.target.value)}/></label>
            <div className="hfc-history"><History items={state?.history ?? []} selected={thread?.id} search={search} select={select} disabled={busy}/></div>
        </aside>}
        <section className="hfc-main" hidden={historyOnly} aria-label={name}>
            <header>
                {!historyOpen && <Button icon="panel" label="Gesprekken bekijken" onClick={() => historyToggle(true)}/>}
                <strong>{thread?.title ?? (historyOpen ? '' : name)}</strong>
                {!historyOpen && <Button icon="edit" label="Nieuw gesprek" disabled={busy} onClick={() => select(null)}/>}
                {state?.permissions.balance && <Button icon="wallet" label="AI-tegoed" aria-expanded={!!balance} onClick={getBalance}/>}
                {mode !== 'page' && <Button icon={expanded?'restore':'expand'} label={expanded?'Terug naar venster':'Volledig scherm'} onClick={() => expand(!expanded)}/>}
                {overlay && <Button icon="close" label="Chat sluiten" onClick={() => { showBalance(null); show(false); }}/>}
                {state?.permissions.balance && balance && <div className="hfc-pop" role="status"><strong>AI-tegoed</strong>{balance}</div>}
            </header>
            {thread || pending ? <div ref={feed} className="hfc-feed" role="region" aria-label="Gesprek" tabIndex={0}
                onScroll={e => {const t=e.currentTarget;follow.current=t.scrollHeight-t.scrollTop-t.clientHeight<60;}}>
                <div className="hfc-width">
                    {messages.map((m,i) => <Message key={i} role={m.role} speaker={<><Icon name="sparkle"/>{name}</>}>{m.text}
                        {m.files?.map((filename,n) => <div className="hfc-upload" key={n}><Icon name="attach"/>{filename}</div>)}
                    </Message>)}
                    {pending && <Message role="user" speaker={null}>{pending}</Message>}
                    {(active || pending || ['failed','cancelled'].includes(thread?.status ?? '')) &&
                        <p role="status" className={'hfc-status'+(polling || pending ? ' hfc-thinking':'')}>{pending?'Versturen…':thread?.progress || statusText[thread?.status ?? ''] || 'Bezig…'}</p>}
                    {actions.includes('resume') && <button className="hfc-action" disabled={busy} onClick={() => run('resume')}>Opdracht hervatten</button>}
                    {state?.permissions.decide && thread?.decision && <Decision key={thread.id+thread.revision} decision={thread.decision}
                        busy={busy} onDecide={(decision,selection)=>run('decide',{decision,selection})}/>}
                </div>
            </div> : <div className="hfc-intro"><Icon name="sparkle"/><h1>Waar kan ik mee helpen?</h1></div>}
            <div className={'hfc-width hfc-bottom'+(!thread && !pending?' hfc-center':'')}>
                {error && <div role="alert">{error} <button type="button" onClick={() => run('open', {}, true)}>Vernieuwen</button></div>}
                {compose}
            </div>
        </section>
    </div>;
}

for (const host of document.querySelectorAll<HTMLElement>('[data-hofmatic-chat]')) {
    createRoot(host).render(<Chat host={host}/>);
}
