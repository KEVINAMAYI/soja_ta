<style>
    .dw-integration {
        --dw-accent: #d75a42;
        --dw-tint: #fceee9;
        --dw-lavender: #e3e3fb;
        --dw-surface: var(--bs-body-bg, #fff);
        --dw-subtle: var(--bs-tertiary-bg, #f7f8fa);
        --dw-text: var(--bs-body-color, #1f2937);
        --dw-muted: var(--bs-secondary-color, #64748b);
        --dw-border: var(--bs-border-color, #e8ebf0);
        color: var(--dw-text);
        font-size: 14px;
        line-height: 1.5;
        min-width: 0;
    }
    .dw-integration [x-cloak] { display: none !important; }
    .dw-integration *, .dw-integration *::before, .dw-integration *::after { box-sizing: border-box; }
    .dw-integration button, .dw-integration input, .dw-integration select { font: inherit; }
    .dw-integration button { cursor: pointer; }
    .dw-integration button:focus-visible, .dw-integration input:focus-visible, .dw-integration select:focus-visible {
        outline: 2px solid var(--dw-accent);
        outline-offset: 3px;
    }
    .dw-integration button:disabled { opacity: .5; cursor: not-allowed; }
    .dw-integration h2 { font-size: 18px; font-weight: 700; margin: 0; color: var(--dw-text); }
    .dw-integration h3 { font-size: 14.5px; font-weight: 700; margin: 0 0 10px; color: var(--dw-text); }
    .dw-integration .dw-heading, .dw-integration .dw-card-heading, .dw-integration .dw-row,
    .dw-integration .dw-footer, .dw-integration .dw-load-row > div:first-child {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
    }
    .dw-integration .dw-heading { align-items: flex-start; flex-wrap: wrap; margin-bottom: 18px; }
    .dw-integration .dw-heading p { color: var(--dw-muted); margin: 3px 0 0; font-size: 13.5px; }
    .dw-integration .dw-button {
        display: inline-flex; align-items: center; justify-content: center; gap: 6px;
        border: 1px solid var(--dw-border); background: var(--dw-surface); color: var(--dw-text);
        padding: 8px 14px; border-radius: 10px; font-size: 13px; font-weight: 600;
    }
    .dw-integration .dw-button:not(:disabled):hover { background: var(--dw-subtle); }
    .dw-integration .dw-primary { background: var(--dw-accent); border-color: var(--dw-accent); color: #fff; }
    .dw-integration .dw-primary:not(:disabled):hover { background: #b8452f; border-color: #b8452f; }
    .dw-integration .dw-notice {
        display: flex; align-items: flex-start; gap: 8px; background: var(--dw-subtle);
        border: 1px solid var(--dw-border); border-radius: 10px; padding: 10px 12px;
        margin: 0 0 16px; color: var(--dw-muted); font-size: 13px;
    }
    .dw-integration .dw-segments {
        display: inline-flex; gap: 4px; background: var(--dw-subtle); padding: 4px;
        border-radius: 12px; margin-bottom: 16px; max-width: 100%; overflow-x: auto;
    }
    .dw-integration .dw-segment {
        display: inline-flex; align-items: center; gap: 6px; border: 0; background: none;
        color: var(--dw-muted); padding: 7px 16px; border-radius: 9px;
        font-size: 13.5px; font-weight: 600; white-space: nowrap;
    }
    .dw-integration .dw-segment.is-active { background: var(--dw-surface); color: var(--dw-accent); box-shadow: 0 1px 2px rgb(16 24 40 / 8%); }
    .dw-integration .dw-pills { display: flex; gap: 6px; margin-bottom: 16px; flex-wrap: wrap; }
    .dw-integration .dw-pill { padding: 6px 14px; border-radius: 99px; border: 1px solid var(--dw-border); background: var(--dw-surface); color: var(--dw-muted); font-weight: 600; font-size: 13px; }
    .dw-integration .dw-pill.is-active { background: var(--dw-lavender); border-color: var(--dw-lavender); color: var(--dw-accent); }
    .dw-integration .dw-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 14px; }
    .dw-integration .dw-stat { background: var(--dw-subtle); border-radius: 14px; padding: 14px 16px; }
    .dw-integration .dw-stat small { color: var(--dw-muted); display: block; margin-bottom: 4px; font-size: 12.5px; }
    .dw-integration .dw-stat strong { font-size: 21px; font-weight: 700; letter-spacing: -.01em; }
    .dw-integration .dw-stat span { display: block; color: var(--dw-muted); font-size: 12px; margin-top: 2px; }
    .dw-integration .dw-card { background: var(--dw-surface); border: 1px solid var(--dw-border); border-radius: 16px; padding: 16px 18px; margin-bottom: 14px; min-width: 0; }
    .dw-integration .dw-card-heading { margin-bottom: 10px; flex-wrap: wrap; }
    .dw-integration .dw-card-heading h3 { margin: 0; }
    .dw-integration .dw-columns { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .dw-integration .dw-badge { display: inline-flex; align-items: center; gap: 5px; padding: 2px 9px; border-radius: 99px; font-size: 11.5px; font-weight: 700; background: var(--dw-subtle); color: var(--dw-muted); white-space: nowrap; }
    .dw-integration .dw-badge::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: currentColor; flex: none; }
    .dw-integration .dw-info { background: #e3f1fa; color: #1982c4; }
    .dw-integration .dw-success { background: #e6f4ea; color: #1e8e3e; }
    .dw-integration .dw-failure { background: #fde7e6; color: #c5221f; }
    .dw-integration .dw-table-wrap { overflow-x: auto; }
    .dw-integration table { width: 100%; border-collapse: collapse; min-width: 600px; }
    .dw-integration th { text-align: left; font-size: 12px; font-weight: 600; color: var(--dw-muted); padding: 8px 10px; border-bottom: 1px solid var(--dw-border); }
    .dw-integration td, .dw-integration tbody th { padding: 10px; border-bottom: 1px solid var(--dw-border); font-size: 13px; }
    .dw-integration tbody th { color: var(--dw-text); }
    .dw-integration tr:last-child td, .dw-integration tr:last-child th { border-bottom: 0; }
    .dw-integration .dw-number { text-align: right; font-variant-numeric: tabular-nums; }
    .dw-integration .dw-compact-table { min-width: 360px; }
    .dw-integration .dw-empty { text-align: center; color: var(--dw-muted); padding: 32px 16px; }
    .dw-integration .dw-row { padding: 10px 0; border-bottom: 1px solid var(--dw-border); }
    .dw-integration .dw-row > div { min-width: 0; max-width: 100%; overflow-wrap: anywhere; }
    .dw-integration .dw-row:last-child { border-bottom: 0; }
    .dw-integration .dw-row small, .dw-integration .dw-option small { display: block; color: var(--dw-muted); font-size: 12px; }
    .dw-integration .dw-muted { color: var(--dw-muted); font-size: 12.5px; margin: 10px 0; }
    .dw-integration .dw-code { background: var(--dw-subtle); border: 1px solid var(--dw-border); border-radius: 12px; padding: 12px; color: var(--dw-muted); font: 12px/1.6 ui-monospace, monospace; overflow-wrap: anywhere; white-space: pre-wrap; }
    .dw-integration .dw-form-fields { border: 0; padding: 0; margin: 0; min-width: 0; }
    .dw-integration .dw-check { display: flex; gap: 8px; align-items: flex-start; font-size: 12.5px; }
    .dw-integration .dw-check input { flex: none; margin-top: 4px; accent-color: var(--dw-accent); }
    .dw-integration .dw-steps { display: flex; gap: 6px; margin-bottom: 16px; flex-wrap: wrap; }
    .dw-integration .dw-steps button { flex: 1; min-width: 120px; text-align: left; padding: 9px 12px; border-radius: 10px; background: var(--dw-subtle); border: 1px solid var(--dw-border); font-size: 13px; color: var(--dw-muted); }
    .dw-integration .dw-steps button.is-active { border-color: var(--dw-accent); background: var(--dw-tint); color: var(--dw-accent); font-weight: 700; }
    .dw-integration .dw-modes { border: 0; padding: 0; margin: 0; min-width: 0; }
    .dw-integration .dw-option { border: 1px solid var(--dw-border); border-radius: 12px; padding: 11px 14px; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center; gap: 10px; }
    .dw-integration .dw-option.is-selected { border-color: var(--dw-accent); background: var(--dw-tint); }
    .dw-integration .dw-option.is-disabled { opacity: .6; cursor: not-allowed; }
    .dw-integration .dw-option input { accent-color: var(--dw-accent); }
    .dw-integration .dw-option strong { font-weight: 600; }
    .dw-integration .dw-field { display: flex; flex-direction: column; gap: 4px; margin-bottom: 10px; min-width: 0; }
    .dw-integration .dw-field label { color: var(--dw-muted); font-size: 12.5px; font-weight: 500; }
    .dw-integration .dw-field input, .dw-integration .dw-field select { width: 100%; min-width: 0; color: var(--dw-text); background: var(--dw-surface); border: 1px solid var(--dw-border); border-radius: 10px; padding: 7px 10px; }
    .dw-integration .dw-field input:disabled { opacity: .65; cursor: not-allowed; }
    .dw-integration .dw-field small, .dw-integration .dw-load-row small { color: var(--dw-muted); font-size: 12px; }
    .dw-integration .dw-inline-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .dw-integration .dw-list { list-style: none; padding: 0; margin: 0; }
    .dw-integration .dw-list li { padding: 9px 0; border-bottom: 1px solid var(--dw-border); }
    .dw-integration .dw-list li:last-child { border: 0; }
    .dw-integration .dw-spaced { margin-top: 16px; }
    .dw-integration .dw-switch { appearance: none; width: 36px; height: 20px; border-radius: 99px; background: var(--dw-border); position: relative; cursor: pointer; flex: none; margin: 0; }
    .dw-integration .dw-switch::after { content: ""; position: absolute; top: 2px; left: 2px; width: 16px; height: 16px; border-radius: 50%; background: #fff; }
    .dw-integration .dw-switch:checked { background: #1e8e3e; }
    .dw-integration .dw-switch:checked::after { left: 18px; }
    .dw-integration .dw-load-row { padding: 10px 0; border-bottom: 1px solid var(--dw-border); }
    .dw-integration .dw-progress { height: 7px; border-radius: 4px; background: var(--dw-border); margin-top: 5px; }
    .dw-integration .dw-footer { margin-top: 4px; }
    .dw-integration .dw-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
    [data-bs-theme="dark"] .dw-integration { --dw-accent: #f08a72; --dw-tint: #3a201b; --dw-lavender: #2b2e52; }
    [data-bs-theme="dark"] .dw-integration .dw-info { background: #12293a; color: #6bb8e8; }
    [data-bs-theme="dark"] .dw-integration .dw-success { background: #16301f; color: #5bc47a; }
    [data-bs-theme="dark"] .dw-integration .dw-failure { background: #3a1816; color: #f07a74; }
    @media (max-width: 900px) { .dw-integration .dw-columns { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 480px) {
        .dw-integration .dw-stats { grid-template-columns: minmax(0, 1fr); }
        .dw-integration .dw-card { padding: 14px; }
        .dw-integration .dw-option { align-items: flex-start; flex-wrap: wrap; }
        .dw-integration .dw-row { flex-wrap: wrap; }
    }
</style>
