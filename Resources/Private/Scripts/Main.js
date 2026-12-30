// The Neos backend sets no viewport, so phones would show the module as a shrunken desktop page.
if (!document.querySelector('meta[name="viewport"]')) {
	const viewport = document.createElement("meta");
	viewport.name = "viewport";
	viewport.content = "width=device-width, initial-scale=1";
	document.head.append(viewport);
}

// htmx loads the details on the first click, every click shows or hides them.
document.addEventListener("click", ({ target }) => {
	const toggle = target.closest(".history-toggle");
	const details = toggle && document.getElementById(toggle.getAttribute("aria-controls"));
	if (!details) {
		return;
	}
	details.hidden = !details.hidden;
	toggle.setAttribute("aria-expanded", String(!details.hidden));
});

// on narrow screens the sidebar is only shown on request
document.addEventListener("click", ({ target }) => {
	const toggle = target.closest(".history-sidebar-toggle");
	const sidebar = toggle && document.getElementById(toggle.getAttribute("aria-controls"));
	if (!sidebar) {
		return;
	}
	toggle.setAttribute("aria-expanded", String(sidebar.classList.toggle("history-sidebar--open")));
});

// htmx asks with the confirm dialog of the browser, the module shows its own dialog instead.
document.addEventListener("htmx:confirm", (event) => {
	const dialog = document.getElementById("history-confirm");
	if (!event.detail.question || !dialog) {
		return;
	}
	event.preventDefault();
	// closing with Escape keeps the value of the last time
	dialog.returnValue = "";
	dialog.addEventListener(
		"close",
		() => dialog.returnValue === "confirm" && event.detail.issueRequest(true),
		{ once: true },
	);
	dialog.showModal();
});

// Once the session has expired, a background request is redirected to the login page, which htmx would paste into the
// module without its styles. Loading the whole page again shows the login page as it should look.
document.addEventListener("htmx:beforeSwap", (event) => {
	if (/\/neos\/login(\?|$)/.test(event.detail.xhr.responseURL)) {
		event.detail.shouldSwap = false;
		window.location.reload();
	}
});
