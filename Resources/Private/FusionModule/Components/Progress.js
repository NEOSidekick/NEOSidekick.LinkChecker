// The run form redirects to the overview, so refreshing never resubmits the crawl.
setInterval(() => {
    if (!document.hidden && !document.querySelector('.link-checker-module details[open]:not(.link-checker-sidebar), .link-checker-module [aria-busy], .link-checker-module dialog[open]')) {
        window.location.reload();
    }
}, 10000);
