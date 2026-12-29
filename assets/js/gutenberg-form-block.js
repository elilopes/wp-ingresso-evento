(function (wp) {
    if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components) return;
    const el = wp.element.createElement;
    const registerBlockType = wp.blocks.registerBlockType;
    const InspectorControls = wp.blockEditor.InspectorControls;
    const useBlockProps = wp.blockEditor.useBlockProps;
    const PanelBody = wp.components.PanelBody;
    const TextControl = wp.components.TextControl;
    const TextareaControl = wp.components.TextareaControl;
    const ToggleControl = wp.components.ToggleControl;
    const ServerSideRender = wp.serverSideRender;
    const CheckboxControl = wp.components.CheckboxControl;
    registerBlockType('wpie/cadastro-evento', {
        edit: function (props) {
            const a = props.attributes;
            const blockProps = useBlockProps({ className: 'wpie-gutenberg-preview' });
            return el(wp.element.Fragment, null,
                el(InspectorControls, null,
                    el(PanelBody, { title: 'Configuração do formulário', initialOpen: true },
                        el(TextControl, { label: 'Título', value: a.heading || '', onChange: function (v) { props.setAttributes({ heading: v }); } }),
                        el(TextareaControl, { label: 'Texto introdutório', value: a.intro || '', onChange: function (v) { props.setAttributes({ intro: v }); } }),
                        el(ToggleControl, { label: 'Exibir título', checked: a.showHeading !== false, onChange: function (v) { props.setAttributes({ showHeading: v }); } }),
                        el(ToggleControl, { label: 'Exibir formulário completo', checked: a.showForm !== false, onChange: function (v) { props.setAttributes({ showForm: v }); } }),
                        el(ToggleControl, { label: 'Formulário retrátil', checked: !!a.collapsible, onChange: function (v) { props.setAttributes({ collapsible: v }); } }),
                        el(ToggleControl, { label: 'Iniciar recolhido', checked: !!a.collapsed, disabled: !a.collapsible, onChange: function (v) { props.setAttributes({ collapsed: v }); } })
                    )
                ),
                el('div', blockProps,
                    el(ServerSideRender, { block: 'wpie/cadastro-evento', attributes: a })
                )
            );
        },
        save: function () { return null; }
    });
})(window.wp);
