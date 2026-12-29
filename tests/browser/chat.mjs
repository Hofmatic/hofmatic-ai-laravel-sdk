import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';

const puppeteer = createRequire(resolve(process.env.HOFMATIC_BROWSER_ROOT || '.', 'package.json'))('puppeteer');
const js = await readFile('dist/chat.js');
const css = await readFile('dist/chat.css');
const browser = await puppeteer.launch({ headless: true, channel: 'chrome' });
try {
    for (const [mode, width] of [['page', 1300], ['page', 390], ['embedded', 780], ['sidebar', 1100], ['floating',390]]) {
        const page = await browser.newPage();
        await page.setViewport({ width, height: 800 });
        page.setDefaultTimeout(5800);
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        const markup = '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/chat.css"><body style="margin:0">'+
            '<div class="hf-chat" data-hofmatic-chat="'+mode+'" data-name="HofmaticAI" data-endpoint="/command" data-csrf="test"></div><script type="module" src="/chat.js"></script>';
        const history = [{id:'test',title:'Planning voor volgende week',updated_at:new Date().toISOString()}];
        const review = mode === 'embedded';
        const upload = mode === 'sidebar';
        const state = { history, thread: null, permissions: {balance: width > 800, decide: review || upload, upload} };
        let sent = 0;
        let needsSetup = mode === 'page' && width === 1300;
        await page.setRequestInterception(true);
        page.on('request', async req => {
            const path = new URL(req.url()).pathname;
            if (path === '/') return req.respond({contentType:'text/html',body:markup});
            if (path === '/chat.css') return req.respond({contentType:'text/css',body:css});
            if (path === '/chat.js') return req.respond({contentType:'text/javascript',body:js});
            if (path !== '/command') return req.abort();
            const data = await req.fetchPostData();
            const action = data.match(/name="action"\r?\n\r?\n(\w+)/)?.[1];
            assert.equal(req.headers()['x-csrf-token'],'test');
            if (action === 'open' && needsSetup) {
                needsSetup = false;
                return req.respond({status:428,contentType:'application/json',
                    body:JSON.stringify({message:'Vraag de beheerder php artisan hofmatic-ai:setup uit te voeren.'})});
            }
            if (action === 'send') {
                sent++;
                state.thread = { ...history[0], messages:[{role:'user',text:'Wat staat er op de planning?'}], status:'queued',actions:['cancel'],revision:1 };
                if (upload) {
                    assert.match(data,/filename="planning.txt"/);
                    state.thread.messages[0].files = ['planning.txt'];
                }
            } else if (action === 'refresh' && upload) {
                state.thread.status = 'waiting_for_review';
                state.thread.revision++;
                state.thread.decision = { label: 'Bijlage lezen', detail:'planning.txt · pagina 1',
                    choices: [{id:'allow_once',label:'Eenmalig toestaan'}, {id:'deny',label:'Weigeren'}] };
            } else if (action === 'refresh' && review) {
                state.thread.status = 'waiting_for_review';
                state.thread.decision = { label: 'Voorstel controleren', changes: [{id:'first',label:'Tijd',before:'09.00',after:'10.00'}],
                    choices: [{id:'approve',label:'Keuze bevestigen',requires_selection:true}] };
            } else if (action === 'refresh' || action === 'decide') {
                if (action === 'decide' && upload) {
                    assert.match(data,/name="decision"\r?\n\r?\nallow_once/);
                    delete state.thread.decision;
                } else if (action === 'decide') {
                    assert.match(data,/name="decision"\r?\n\r?\napprove/);
                    assert.match(data,/name="selection\[\]"\r?\n\r?\nfirst/);
                    delete state.thread.decision;
                }
                state.thread.messages.push({role:'assistant',text:'Maandag starten we met de nieuwe planning. <b>tekst</b>'});
                state.thread.status='completed'; state.thread.actions=[];
            }
            return req.respond({contentType:'application/json',body:JSON.stringify(action === 'balance'?{percentage:75,tokens:12}:state)});
        });
        await page.goto('https://chat.test/');
        if (mode === 'page' && width === 1300) {
            await page.waitForSelector('[role=alert] button');
            assert.match(await page.$eval('[role=alert]', el => el.textContent), /hofmatic-ai:setup/);
            await page.click('[role=alert] button');
        }
        if (['sidebar','floating'].includes(mode)) await page.click('.hfc-launch');
        await page.waitForSelector('textarea:enabled');
        assert.equal(await page.$('[aria-label="AI-tegoed"]') !== null, width > 800);
        if (process.env.HOFMATIC_SHOTS) await page.screenshot({path:resolve(process.env.HOFMATIC_SHOTS,mode+width+'.png')});
        await page.type('textarea','Wat staat er op de planning?');
        if (['sidebar','floating'].includes(mode)) {
            await page.click('[aria-label="Chat sluiten"]');
            await page.click('.hfc-launch');
            await page.waitForSelector('textarea:enabled');
            assert.equal(await page.$eval('textarea', t=>t.value),'Wat staat er op de planning?');
        }
        if (mode !== 'page') {
            await page.click('[aria-label="Volledig scherm"]');
            assert.equal(await page.$eval('textarea', t=>t.value),'Wat staat er op de planning?');
        }
        if (upload) {
            await page.$eval('input[type=file]', input => {
                const transfer = new DataTransfer();
                transfer.items.add(new File(['Maandag'], 'planning.txt', {type:'text/plain'}));
                input.files = transfer.files;
                input.dispatchEvent(new Event('change', {bubbles:true}));
            });
            await page.waitForSelector('.hfc-files');
        }
        await page.click('[aria-label="Versturen"]');
        if (upload) {
            await page.waitForSelector('.hfc-detail');
            assert.equal(await page.$eval('.hfc-upload', el=>el.textContent),'planning.txt');
            assert.match(await page.$eval('.hfc-detail', el=>el.textContent),/pagina 1/);
            await page.click('.hfc-decision button');
        }
        if (review) {
            await page.waitForSelector('.hfc-decision button:disabled');
            await page.click('.hfc-decision input');
            await page.click('.hfc-decision button:enabled');
        }
        await page.waitForSelector('.hfc-answer');
        assert.equal(sent,1);
        assert.equal(await page.$('.hfc-answer b'),null);
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth), true);
        if (width > 800) {
            await page.click('[aria-label="AI-tegoed"]');
            await page.waitForFunction(()=>document.querySelector('.hfc-pop')?.textContent.includes('75%'));
        }
        if (process.env.HOFMATIC_SHOTS) await page.screenshot({path:resolve(process.env.HOFMATIC_SHOTS,mode+width+'-reply.png')});
        if (!await page.$('.hfc-rail')) await page.click('[aria-label="Gesprekken bekijken"]');
        await page.type('input[type=search]','niets');
        assert.equal(await page.$('.hfc-history li'),null);
        assert.deepEqual(errors,[]);
        console.log(mode, width, 'OK');
        await page.close();
    }
} finally { await browser.close(); }
