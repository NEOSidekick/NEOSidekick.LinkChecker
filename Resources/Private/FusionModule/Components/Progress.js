// The run form redirects to the overview, so refreshing never resubmits the crawl.
setInterval(() => {
    if (!document.hidden && !document.querySelector('.link-checker-module details[open]:not(.link-checker-sidebar)')) {
        window.location.reload();
    }
}, 10000);
