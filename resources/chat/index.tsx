// @hofmatic/ai-chat · shared React source. Distributed by resources/chat/build.mjs.
import React, { type KeyboardEvent, type ReactNode, type Ref, type TextareaHTMLAttributes } from 'react';

type Summary = { id: string; title: string; updated_at?: string | null };
type ClassMap = Partial<Record<'empty' | 'item' | 'title' | 'date' | 'heading' | 'list', string>>;

function group(iso?: string | null) {
    if (!iso) return 'Recente gesprekken';
    const day = new Date();
    day.setHours(0, 0, 0, 0);
    const time = Date.parse(iso);
    if (time >= day.getTime()) return 'Vandaag';
    day.setDate(day.getDate() - 1);
    if (time >= day.getTime()) return 'Gisteren';
    day.setDate(day.getDate() - 6);
    return time >= day.getTime() ? 'Afgelopen week' : 'Eerder';
}

function timestamp(iso: string) {
    const date = new Date(iso);
    if (date.toDateString() === new Date().toDateString()) {
        return date.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' });
    }
    return date.toLocaleDateString('nl-NL', { day: 'numeric', month: 'short',
        ...(date.getFullYear() === new Date().getFullYear() ? {} : { year: 'numeric' }) });
}

export function History<T extends Summary>({ items, search, selected, disabled, select, status,
    classes = {}, current = 'page', heading: Heading = 'h2' }: {
    items: T[]; search: string; selected?: string | null; disabled?: boolean;
    select: (id: string) => void; status?: (item: T) => ReactNode; classes?: ClassMap;
    current?: 'page' | 'true'; heading?: 'h2' | 'h3';
}) {
    const term = search.trim().toLocaleLowerCase('nl');
    const matches = items.filter(item => item.title.toLocaleLowerCase('nl').includes(term));
    if (!matches.length) return <p className={classes.empty}>{items.length ? 'Geen gesprekken met deze naam.' : 'Na je eerste bericht verschijnt je gesprek hier.'}</p>;
    return <ul className={classes.list}>{matches.map((item, index) => <li key={item.id}>
        {(!index || group(item.updated_at) !== group(matches[index - 1].updated_at)) &&
            <Heading className={classes.heading}>{group(item.updated_at)}</Heading>}
        <button type="button" className={classes.item} title={item.title} disabled={disabled}
            aria-current={selected === item.id ? current : undefined} onClick={() => select(item.id)}>
            <span className={classes.title}>{item.title}</span>
            {item.updated_at && <time className={classes.date} dateTime={item.updated_at}>{timestamp(item.updated_at)}</time>}
            {status && <small>{status(item)}</small>}
        </button>
    </li>)}</ul>;
}

export const ChatInput = React.forwardRef<HTMLTextAreaElement, Omit<TextareaHTMLAttributes<HTMLTextAreaElement>, 'onChange'> & {
    onText: (text: string) => void; onSend: (event: KeyboardEvent<HTMLTextAreaElement>) => void;
}>(function ChatInput({ onText, onSend, ...props }, ref) {
    return <textarea ref={ref} rows={1} placeholder="Schrijf een bericht…" {...props}
        onChange={event => onText(event.target.value)}
        onKeyDown={event => {
            if (event.key !== 'Enter' || event.shiftKey || event.altKey || event.metaKey || event.ctrlKey ||
                event.nativeEvent.isComposing || event.nativeEvent.keyCode === 229 ||
                !window.matchMedia('(pointer: fine)').matches) return;
            event.preventDefault();
            onSend(event);
        }} />;
});

export function Message({ role, speaker, activity, children, elementRef, classes = {} }: {
    role: 'user' | 'assistant'; speaker: ReactNode; activity?: ReactNode; children: ReactNode;
    elementRef?: Ref<HTMLDivElement>;
    classes?: Partial<Record<'user' | 'bubble' | 'hidden' | 'assistant' | 'speaker' | 'header', string>>;
}) {
    if (role === 'user') {
        const content = <><span className={classes.hidden ?? 'hfc-sr'}>Jij: </span>{children}</>;
        return <div ref={elementRef} className={classes.user ?? 'hfc-question'}>
            {classes.bubble ? <div className={classes.bubble}>{content}</div> : content}
        </div>;
    }
    return <div ref={elementRef} className={classes.assistant ?? 'hfc-answer'}>
        <div className={classes.header}><div className={classes.speaker ?? 'hfc-speaker'}>{speaker}</div>{activity}</div>
        {children}
    </div>;
}
