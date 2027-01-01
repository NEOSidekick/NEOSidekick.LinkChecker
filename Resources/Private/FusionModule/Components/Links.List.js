
class Direction
{
    /**
     * @param {String} direction
     * @internal
     */
    constructor(
        direction,
    ) {
        this.direction = direction;
    }

    static tryFrom(direction)
    {
        switch (direction) {
            case 'asc':
                return new Direction('asc');
            case 'desc':
                return new Direction('desc');
            default:
                return null;
        }
    }

    static ascending()
    {
        return new Direction('asc');
    }

    static descending()
    {
        return new Direction('desc');
    }

    toFontawesomeIcon()
    {
        switch (this.direction) {
            case 'asc':
                return 'fa-sort-amount-down';
            case 'desc':
                return 'fa-sort-amount-up';
        }
    }

    toFactor()
    {
        switch (this.direction) {
            case 'asc':
                return 1;
            case 'desc':
                return -1;
        }
    }

    toOpposite()
    {
        switch (this.direction) {
            case 'asc':
                return new Direction('desc');
            case 'desc':
                return new Direction('asc');
        }
    }

    toString()
    {
        return this.direction;
    }
}


/**
 * @param {HTMLTableCellElement} header
 * @param {String} iconName
 */
const addIconToHeader = (header, iconName) => {
    header.innerHTML = header.innerHTML + ` <i class="fas ${iconName}"></i>`;
}

/**
 * @param {HTMLTableCellElement} header
 */
const tryRemoveIconFromHeader = (header) => {
    const icon = header.querySelector('i');
    if (icon) {
        header.removeChild(icon);
    }
}

/**
 * inspired by https://htmldom.dev/sort-a-table-by-clicking-its-headers/
 *
 * @param {Object} props
 * @param {HTMLTableElement} props.table
 * @param {HTMLTableCellElement} props.header
 * @param {Number} props.columnIndex
 */
const createSortColumnByIndex = ({table, header, columnIndex}) => () => {
    const tableBody = table.querySelector('tbody');
    const rows = tableBody.querySelectorAll('tr');

    table.querySelectorAll('[data-sort-column]').forEach((headerWithPossibleIcon) => {
        tryRemoveIconFromHeader(headerWithPossibleIcon);
    });

    const currentDirection = Direction.tryFrom(header.getAttribute('data-sort-column'))
    const direction = currentDirection ? currentDirection.toOpposite() : Direction.ascending();

    addIconToHeader(header, direction.toFontawesomeIcon());

    header.setAttribute('data-sort-column', direction.toString());

    // Clone the rows
    const newRows = Array.from(rows);

    // Sort rows by the content of cells
    newRows.sort((rowA, rowB) => {
        // Get the content of cells
        const cellA = rowA.querySelectorAll('td')[columnIndex].innerHTML;
        const cellB = rowB.querySelectorAll('td')[columnIndex].innerHTML;

        switch (true) {
            case cellA > cellB:
                return 1 * direction.toFactor();
            case cellA < cellB:
                return -1 * direction.toFactor();
            case cellA === cellB:
                return 0;
        }
    });

    for (const row of [...rows]) {
        tableBody.removeChild(row)
    }


    for (const newRow of [...newRows]) {
        tableBody.appendChild(newRow);
    }
}

document.querySelectorAll("[data-sort-table]").forEach((table) => {
    const headers = table.querySelectorAll('th');

    [...headers].forEach((header, columnIndex) => {
        if (header.getAttribute('data-sort-column') === null) {
            return;
        }
        header.addEventListener('click', createSortColumnByIndex({columnIndex, header, table}));
    })
})

function formatAssistantReport({issues, sources, targets, statusCodes, labels, overallSummary, healthScore, filters, matchingRows}) {
    // Keep page titles and URLs inside a single Markdown code span, even when they contain backticks.
    function literal(value) {
        const text = String(value).replace(/[\r\n\u2028\u2029]+/g, ' ');
        const longest = (text.match(/`+/g) || []).reduce((max, run) => Math.max(max, run.length), 0);
        const fence = '`'.repeat(longest + 1);
        return fence + (fence.length > 1 ? ' ' + text + ' ' : text) + fence;
    }

    const groups = new Map();
    const sourceUses = new Map();
    const destinations = new Set();
    const sites = new Set();
    let occurrences = 0;
    for (const issue of issues) {
        destinations.add(targets[issue.target].target);
        const source = sources[issue.source];
        const domain = source.domain || source.url.match(/^https?:\/\/([^/]+)/i)?.[1];
        if (domain) sites.add(domain.toLowerCase());
        const key = issue.statusCode + '/' + issue.state;
        if (!groups.has(key)) {
            groups.set(key, {statusCode: issue.statusCode, state: issue.state, byTarget: new Map()});
        }
        const {byTarget} = groups.get(key);
        if (!byTarget.has(issue.target)) byTarget.set(issue.target, []);
        byTarget.get(issue.target).push(issue);
        sourceUses.set(issue.source, (sourceUses.get(issue.source) || 0) + 1);
        occurrences += issue.occurrences;
    }

    const summary = Object.entries(overallSummary).map(([name, count]) => name + ' ' + count);
    if (healthScore != null) summary.unshift(labels.health + ' ' + healthScore + '%');
    // The chat card summarizes just this batch. The overall summary can include other filtered-out links.
    const lines = [
        '## NEOSidekick Link Checker · ' + labels.findings + ' ' + issues.length
            + (occurrences < matchingRows ? ' (' + occurrences + '/' + matchingRows + ')' : '')
            + ' · ' + labels.targets + ' ' + destinations.size + ' · ' + labels.sites + ' ' + sites.size,
        summary.join(' · '),
    ];
    const context = Object.entries(filters)
        .filter(([, value]) => value != null && value !== 'all')
        .map(([name, value]) => labels[name] + ' ' + literal(value));
    const origin = sources[issues[0].source].url.match(/^https?:\/\/[^/]+/)?.[0];
    const base = origin && issues.every(issue => sources[issue.source].url.startsWith(origin + '/')) ? origin : '';
    if (base) context.push(labels.domain + ' ' + literal(base));
    const date = issues[0].checkedAt.slice(0, 10);
    const offset = issues[0].checkedAt.slice(19);
    const sameDay = issues.every(issue => issue.checkedAt.startsWith(date) && issue.checkedAt.slice(19) === offset);
    if (sameDay) context.push(labels.checked + ' ' + date + ' (UTC' + offset + ')');
    if (context.length) lines.push(context.join(' · '));

    const seen = new Set();
    function sourceDescription(id) {
        const source = sources[id];
        const url = source.url.slice(base.length);
        const title = source.label && source.label !== url && source.label !== source.url ? source.label : null;
        const prefix = sourceUses.get(id) > 1 ? id.toUpperCase() + ' ' : '';
        if (seen.has(id)) return url.length <= 60 ? prefix + literal(url) : id.toUpperCase();
        seen.add(id);
        const details = [title, url, source.path, source.nodeIdentifier, source.editUrl];
        if (source.domain && !source.url.includes('//' + source.domain + '/')) details.push(source.domain);
        return prefix + [...new Set(details.filter(Boolean))].map(literal).join(' · ');
    }

    for (const {statusCode, state, byTarget} of groups.values()) {
        const status = statusCodes['status' + statusCode] ?? statusCode;
        lines.push('', '### ' + (labels[state] || state) + ' · ' + status);
        for (const [id, findings] of byTarget) {
            const {target, label, path, url, type} = targets[id];
            const details = [...new Set([target, label, path, url].filter(Boolean))].map(literal);
            lines.push('- ' + details.join(' · ') + ' (' + type + ')');
            for (const issue of findings) {
                const count = issue.occurrences > 1 ? ' ×' + issue.occurrences : '';
                const time = sameDay ? issue.checkedAt.slice(11, 19) : issue.checkedAt;
                lines.push('  - ' + sourceDescription(issue.source) + count + ' · ' + time);
            }
        }
    }
    return lines.join('\n');
}

function createAssistantPrompt(instructions, data) {
    const maxTokens = 50_000;
    // Sampled Link Checker prompts with URLs, node IDs and timestamps used about two UTF-8 bytes per token.
    const encoder = new TextEncoder();
    const estimateTokens = text => Math.ceil(encoder.encode(text).length / 2);
    const render = count => instructions + '\n\n' + formatAssistantReport({
        ...data,
        issues: data.issues.slice(0, count),
    });

    // Fit a prefix of whole findings, including the actual grouped headings and shared source details.
    let best = {count: 0, prompt: ''};
    let upper = data.issues.length;
    let count = upper;
    while (count > best.count) {
        const prompt = render(count);
        if (estimateTokens(prompt) <= maxTokens) {
            best = {count, prompt};
        } else {
            upper = count - 1;
        }
        count = Math.ceil((best.count + upper) / 2);
    }
    return best;
}

document.querySelectorAll('.link-checker-assistant__copy').forEach((button) => {
    const notice = button.closest('.link-checker-assistant');
    const next = notice.querySelector('a');
    const intro = notice.querySelector('.link-checker-assistant__intro');
    const data = JSON.parse(button.dataset.findings);
    const {count, prompt} = createAssistantPrompt(button.dataset.instructions, data);
    if (count === 0) {
        intro.textContent = data.labels.tooLarge;
        button.hidden = true;
        return;
    }
    if (data.isPartial || count < data.issues.length) {
        intro.textContent = count === 1 ? data.labels.batchOne : data.labels.batchMany.replace('%count%', count);
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        let copied = false;
        try {
            await navigator.clipboard.writeText(prompt);
            copied = true;
        } catch {
            const textarea = notice.querySelector('textarea');
            textarea.value = prompt;
            textarea.hidden = false;
            textarea.focus({preventScroll: true});
            textarea.select();
        }
        intro.hidden = true;
        notice.querySelector(copied ? '.link-checker-assistant__success' : '.link-checker-assistant__manual').hidden = false;
        button.hidden = true;
        next.hidden = false;
        if (copied) next.focus({preventScroll: true});
    });
});
