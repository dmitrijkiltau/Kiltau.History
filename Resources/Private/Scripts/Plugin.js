// Adds a button to the toolbar of the page editor that opens the history of the current page. It takes React and the
// Neos components from the running backend, so it can be built without the toolchain for Neos UI plugins.
const api = window["@Neos:HostPluginAPI"];

api?.["@manifest"]("Kiltau.History:HistoryButton", {}, (globalRegistry, { frontendConfiguration, routes }) => {
	// the route of a core module shows where the backend is, also if Neos runs in a subdirectory
	const userSettingsUri = routes?.core?.modules?.userSettings;
	if (!frontendConfiguration?.["Kiltau.History:Module"]?.isAllowed || !userSettingsUri) {
		return;
	}
	const moduleUri = userSettingsUri.replace("user/usersettings", "management/history");

	const { React, reactRedux } = api["@vendor"]();
	const { NeosUiReduxStore, NeosUiI18n, ReactUiComponents } = api["@NeosProjectPackages"]();

	const HistoryButton = reactRedux.connect((state) => ({
		documentId: NeosUiReduxStore.selectors.CR.Nodes.documentNodeSelector(state)?.identifier,
	}))(({ documentId }) => {
		const label = NeosUiI18n.translate("Kiltau.History:Main:editor.history", "History of this page");
		return React.createElement(ReactUiComponents.IconButton, {
			icon: "history",
			title: label,
			"aria-label": label,
			disabled: !documentId,
			onClick: () => {
				const uri = new URL(moduleUri, window.location.href);
				uri.searchParams.set("moduleArguments[document]", documentId);
				// a new tab keeps the editor as it is
				window.open(uri, "_blank", "noopener");
			},
		});
	});

	globalRegistry.get("containers").set("SecondaryToolbar/Right/HistoryButton", HistoryButton);
});
