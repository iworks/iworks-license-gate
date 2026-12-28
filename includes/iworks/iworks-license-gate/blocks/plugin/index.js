/* global wp */
(function (
	blocks,
	element,
	components,
	blockEditor,
	data,
	serverSideRender,
	i18n,
) {
	var el = element.createElement;
	var Fragment = element.Fragment;
	var __ = i18n.__;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;
	var PanelBody = components.PanelBody;
	var ToggleControl = components.ToggleControl;

	blocks.registerBlockType("iworks-license-gate/plugin", {
		edit: function (props) {
			var attributes = props.attributes;
			var blockProps = useBlockProps();
			var inspector = el(
				InspectorControls,
				{},
				el(
					PanelBody,
					{
						title: __("Product", "iworks-license-gate"),
						initialOpen: true,
					},
					el(
						"p",
						{ style: { margin: "0 0 12px" } },
						__(
							"This block shows the product connected to this post.",
							"iworks-license-gate",
						),
					),
					el(ToggleControl, {
						label: __("Show title", "iworks-license-gate"),
						checked: !!attributes.show_title,
						onChange: function (value) {
							props.setAttributes({ show_title: value });
						},
					}),
					el(ToggleControl, {
						label: __("Show version", "iworks-license-gate"),
						checked: !!attributes.show_version,
						onChange: function (value) {
							props.setAttributes({ show_version: value });
						},
					}),
					el(ToggleControl, {
						label: __("Show description", "iworks-license-gate"),
						checked: !!attributes.show_description,
						onChange: function (value) {
							props.setAttributes({ show_description: value });
						},
					}),
					el(ToggleControl, {
						label: __(
							"Show free version download link (only when a free package is available)",
							"iworks-license-gate",
						),
						checked: !!attributes.show_free_download,
						onChange: function (value) {
							props.setAttributes({ show_free_download: value });
						},
					}),
					el(ToggleControl, {
						label: __("Show requirements", "iworks-license-gate"),
						checked: !!attributes.show_requirements,
						onChange: function (value) {
							props.setAttributes({ show_requirements: value });
						},
					}),
				),
			);
			var postId = wp.data.select("core/editor").getCurrentPostId();
			var body;
			if (!postId) {
				body = el(
					"p",
					{ style: { fontStyle: "italic" } },
					__(
						"Save the post to see the preview.",
						"iworks-license-gate",
					),
				);
			} else {
				body = el(
					"div",
					{ style: { position: "relative" } },
					el(serverSideRender, {
						block: "iworks-license-gate/plugin",
						attributes: attributes,
						context: { postId: postId },
					}),
				);
			}
			return el(Fragment, {}, inspector, el("div", blockProps, body));
		},
	});
})(
	window.wp.blocks,
	window.wp.element,
	window.wp.components,
	window.wp.blockEditor,
	window.wp.data,
	window.wp.serverSideRender,
	window.wp.i18n,
);
