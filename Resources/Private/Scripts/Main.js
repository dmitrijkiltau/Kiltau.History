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
