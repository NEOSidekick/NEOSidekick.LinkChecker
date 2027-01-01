const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');

const script = readFileSync(__dirname + '/../../Resources/Private/FusionModule/Components/Links.List.js', 'utf8');
const {formatAssistantReport: format, createAssistantPrompt} = runInNewContext(
    script + '\n({formatAssistantReport, createAssistantPrompt})',
    {document: {querySelectorAll: () => []}, TextEncoder}
);

function report() {
    const issue = {statusCode: 404, state: 'broken', checkedAt: '2026-07-01T10:00:00+02:00', occurrences: 1};
    return {
        labels: {findings: 'Findings', targets: 'Targets', sites: 'Websites', health: 'Health', checked: 'Checked', domain: 'Domain', broken: 'Error', warning: 'Warning', statusCode: 'Status'},
        overallSummary: {'Broken links': 4},
        healthScore: 0,
        matchingRows: 4,
        filters: {statusCode: 'all', domain: 'all'},
        statusCodes: {status404: 'Not Found (404)', status0: 'Timeout (0)'},
        targets: {
            t1: {target: 'https://other.example/old', type: 'externalUrl'},
            t2: {target: 'node://missing', label: 'Hidden', type: 'internalNode', path: '/sites/hidden'},
        },
        sources: {
            s1: {url: 'https://site.example/news', nodeIdentifier: 'node-id', editUrl: '/neos/edit'},
            s2: {url: 'https://site.example/about'},
        },
        issues: [
            {...issue, source: 's1', target: 't1', occurrences: 2},
            {...issue, source: 's1', target: 't2'},
            {...issue, source: 's2', target: 't1'},
        ],
    };
}

test('groups non-adjacent findings and retains occurrence counts and edit details once', () => {
    const text = format(report());
    assert.match(text, /^## NEOSidekick Link Checker · Findings 3 · Targets 2 · Websites 1\nHealth 0%/);
    assert.equal(text.match(/other\.example/g).length, 1);
    assert.equal(text.match(/site\.example/g).length, 1);
    assert.equal(text.match(/node-id/g).length, 1);
    assert.match(text, /Not Found \(404\)\n- .*\/old.*\n  - S1 .*news.*node-id.*neos\/edit.* ×2 · 10:00:00\n  - .*about.*\n- .*node:\/\/missing.*Hidden.*sites\/hidden.*\n  - S1 /);
    assert.doesNotMatch(text, /"issues"|all/);
});

test('counts distinct destinations and source sites in the copied batch independently of the global summary', () => {
    const data = report();
    data.labels.findings = 'Fundstellen';
    data.labels.targets = 'Linkziele';
    data.overallSummary = {'Fehlerhafte Linkziele': 77};
    data.sources.s2.domain = 'another.example';
    data.targets.t3 = {...data.targets.t1, label: 'Translated label'};
    data.issues[2].target = 't3';
    data.matchingRows = 701;
    const text = format(data);
    assert.equal(text.split('\n')[0], '## NEOSidekick Link Checker · Fundstellen 3 (4/701) · Linkziele 2 · Websites 2');
});

test('keeps status zero, warnings, active filters, mixed dates and untrusted labels distinct', () => {
    const data = report();
    data.filters.statusCode = '0';
    data.issues[2].statusCode = 0;
    data.issues[2].state = 'warning';
    data.issues[2].checkedAt = '2026-07-02T10:00:00+02:00';
    data.sources.s2.label = 'A `title`\n### fake heading';
    const text = format(data);
    assert.match(text, /Status `0`/);
    assert.match(text, /\n### Warning · Timeout \(0\)\n- .*other\.example/);
    assert.match(text, /`` A `title` ### fake heading ``/);
    assert.match(text, /2026-07-02T10:00:00\+02:00/);
});

test('fits 1000 compact findings in one prompt without repeating long source URLs', () => {
    const data = report();
    data.sources.s1.url += 'x'.repeat(5000);
    data.matchingRows = 1200;
    data.issues = Array.from({length: 1000}, (_, i) => {
        data.targets['t' + i] = {target: 'https://other.example/' + i, type: 'externalUrl'};
        return {...data.issues[1], target: 't' + i};
    });
    const {prompt: text, count} = createAssistantPrompt('Please check.', data);
    assert.equal(count, 1000);
    assert.match(text, /Findings 1000 \(1000\/1200\) · Targets 1000 · Websites 1/);
    assert.equal(text.match(/^  - /gm).length, 1000);
    assert.match(text, /other\.example\/999/);
    assert.equal(text.match(/x{5000}/g).length, 1);
    assert.ok(text.length < JSON.stringify(data).length);
});

test('budgets the full localized prompt, preserves complete URLs and recalculates the batch summary', () => {
    const data = report();
    data.matchingRows = 1000;
    data.issues = Array.from({length: 1000}, (_, i) => {
        const id = 't' + i;
        data.targets[id] = {target: 'https://other.example/' + i + '/' + 'über-uns/'.repeat(40), type: 'externalUrl'};
        return {...data.issues[0], occurrences: 1, source: i === 999 ? 's2' : 's1', target: id};
    });
    data.sources.s2.url = 'https://another.example/news';
    const instructions = 'Prüfe die Links. '.repeat(200);
    const {prompt, count} = createAssistantPrompt(instructions, data);
    assert.ok(count > 0 && count < 1000);
    assert.ok(count < createAssistantPrompt('Check.', data).count);
    assert.ok(prompt.startsWith(instructions + '\n\n'));
    assert.ok(prompt.includes('Findings ' + count + ' (' + count + '/1000) · Targets ' + count + ' · Websites 1'));
    assert.ok(prompt.includes(data.targets['t' + (count - 1)].target));
    assert.ok(!prompt.includes(data.targets['t' + count].target));
    assert.equal(prompt.match(/^  - /gm).length, count);
    assert.ok(Buffer.byteLength(prompt) <= 100000);
    const next = format({...data, issues: data.issues.slice(0, count + 1)});
    assert.ok(Buffer.byteLength(instructions + '\n\n' + next) > 100000);
});

test('does not copy a partial URL when even one finding exceeds the budget', () => {
    const data = report();
    data.targets.t1.target += 'a'.repeat(100000);
    assert.equal(createAssistantPrompt('Check.', data).count, 0);
});
