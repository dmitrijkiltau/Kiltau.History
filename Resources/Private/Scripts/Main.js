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
