<!doctype html>
<html lang="bg">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Разписание · ФИИ</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root { --ink: var(--ui-text); --muted: var(--ui-muted); --line: var(--ui-line); --paper: var(--ui-panel); --canvas: var(--ui-canvas); --green: var(--ui-primary); --green-soft: #e8f2ec; --orange: #a64b20; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--canvas); color: var(--ink); font: 14px/1.45 Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        a { color: inherit; text-decoration: none; }
        button, input, select { font: inherit; }
        .shell { max-width: 1900px; margin: auto; padding: 16px clamp(14px, 2vw, 30px) 32px; }
        .topbar { display: flex; align-items: center; justify-content: space-between; gap: 18px; margin-bottom: 16px; }
        .brand { display: flex; align-items: center; gap: 12px; font-size: 15px; font-weight: 750; letter-spacing: -.02em; }
        .mark { display: grid; width: 40px; height: 40px; place-items: center; border-radius: 13px; background: var(--green); color: white; font-family: Georgia, serif; font-size: 20px; }
        .toplinks { display: flex; align-items: center; gap: 16px; color: var(--muted); font-size: 13px; }
        .toplinks form { margin: 0; }
        .toplinks button { border: 0; background: transparent; color: inherit; cursor: pointer; }
        .eyebrow { color: var(--green); text-transform: uppercase; letter-spacing: .13em; font-size: 10px; font-weight: 800; }
        h1 { margin: 3px 0 0; font-size: clamp(23px, 2.4vw, 30px); letter-spacing: -.04em; line-height: 1.1; }
        .heading { display: flex; align-items: center; justify-content: space-between; gap: 18px; margin-bottom: 14px; }
        .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .button { display: inline-flex; min-height: 38px; align-items: center; justify-content: center; gap: 8px; padding: 0 12px; border: 1px solid var(--line); border-radius: 9px; background: var(--paper); color: var(--ink); font-weight: 650; cursor: pointer; }
        .button.primary { border-color: var(--green); background: var(--green); color: #fff; }
        .button:hover { border-color: var(--ui-primary-active); }
        .layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(290px, 350px); align-items: start; gap: 14px; }
        .layout.pool-collapsed { grid-template-columns: minmax(0, 1fr) 58px; }
        .panel { border: 1px solid var(--line); border-radius: 15px; background: var(--paper); box-shadow: 0 7px 25px rgba(32, 54, 41, .035); }
        .filters { margin-bottom: 12px; padding: 11px 13px; }
        .filters form { display: grid; grid-template-columns: minmax(145px, 1fr) minmax(135px, .75fr) minmax(115px, .55fr) minmax(210px, 1.5fr) auto; align-items: end; gap: 10px; }
        .filters .filter-status { align-self: center; color: var(--muted); font-size: 11px; }
        .filters .filter-status strong { color: var(--ink); }
        .panel-title { margin: 0 0 15px; font-size: 14px; font-weight: 750; }
        label { display: block; margin: 8px 0 5px; color: var(--muted); font-size: 11px; font-weight: 650; }
        input, select, textarea { width: 100%; min-height: 38px; padding: 0 10px; border: 1px solid var(--line); border-radius: 8px; background: white; color: var(--ink); }
        .filter-button { min-width: 82px; }
        .meta { margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--line); color: var(--muted); font-size: 11px; }
        .meta strong { display: inline; margin: 0 5px 0 0; color: var(--ink); font-size: 11px; }
        .curriculum-meta { display: flex; align-items: center; gap: 12px; margin: 0 0 10px; color: var(--muted); font-size: 11px; }
        .curriculum-meta details { margin: 0; }
        .curriculum-meta summary { font-size: 11px; }
        .curriculum-meta ul { margin: 8px 0 0; padding-left: 18px; }
        .schedule { overflow: hidden; }
        .schedule-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 15px; border-bottom: 1px solid var(--line); }
        .schedule-head .panel-title { margin: 0; font-size: 15px; }
        .week-caption { color: var(--muted); font-size: 12px; }
        .schedule-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 9px; padding: 9px 14px; border-bottom: 1px solid var(--line); }
        .view-switch { display: flex; flex-wrap: wrap; gap: 4px; padding: 3px; border: 1px solid var(--line); border-radius: 10px; background: #F7F9F7; }
        .view-switch a { display: inline-flex; min-height: 30px; align-items: center; padding: 0 9px; border-radius: 7px; color: var(--muted); font-size: 11px; font-weight: 700; }
        .view-switch a[aria-current="page"] { background: var(--green); color: #fff; }
        .week-schedule + .week-schedule { margin-top: 9px; }
        .week-title { margin: 3px 10px 0; color: var(--green); font-size: 12px; font-weight: 800; }
        .grid-wrap { padding: 6px 8px 10px; }
        table { width: 100%; min-width: 760px; border-collapse: separate; border-spacing: 4px; table-layout: fixed; }
        th { padding: 5px 7px; color: var(--muted); font-size: 10px; font-weight: 750; text-align: left; text-transform: uppercase; letter-spacing: .06em; }
        th:first-child { width: 104px; }
        td { vertical-align: top; }
        .block-label { min-height: 83px; padding: 9px 7px; border-radius: 8px; background: #F3F6F4; color: var(--muted); font-size: 10px; }
        .block-label strong { display: block; margin-bottom: 4px; color: var(--ink); font-size: 11px; }
        .dropzone { min-height: 83px; padding: 4px; border: 1px dashed #DCE5DE; border-radius: 8px; background: #FBFCFB; transition: background .12s, border-color .12s; }
        .dropzone.over { border-color: var(--green); background: var(--green-soft); }
        .lesson { margin: 0 0 4px; padding: 7px; cursor: grab; border-left:5px solid var(--teacher-color,#F3F6F4); background:var(--teacher-color-soft,#F3F6F4); }
        .lesson.flow-entry { border:1px dashed #8066B4; border-left:5px solid var(--teacher-color,#F3F6F4); }
        .lesson[draggable="false"] { cursor: default; }
        .lesson-title { display: block; overflow: hidden; font-size: 11px; font-weight: 750; line-height: 1.3; text-overflow: ellipsis; }
        .lesson > .lesson-time { display: block; margin-top: 3px; color: var(--ink); font-size: 10px; font-weight: 750; line-height: 1.35; }
        .lesson-meta { display: block; margin-top: 4px; color: var(--muted); font-size: 9px; line-height: 1.4; }
        .lesson-compact { display: flex; flex-wrap: wrap; gap: 2px 6px; margin-top: 4px; color: var(--muted); font-size: 9px; line-height: 1.3; }
        .lesson-compact .lesson-time { color: var(--ink); font-weight: 750; }
        .lesson-compact .lesson-hours { color: var(--green); font-weight: 750; }
        .lesson-badge { margin-top: 5px; }
        .flow-marker { display:inline-flex; align-items:center; gap:4px; margin-top:5px; padding:2px 6px; border:1px solid #8066B4; border-radius:999px; background:#F7F2FF; color:#563992; font-size:9px; font-weight:800; }
        .pool-subject-edit-trigger { width: 100%; margin-top: 8px; }
        .curriculum-subject-editor-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .curriculum-subject-editor-form label { margin: 0; }
        .curriculum-subject-editor-form .span { grid-column: 1 / -1; }
        .editor-issues { margin: 8px 0; padding: 7px 10px; border: 1px solid #F0D8D4; border-radius: 8px; background: #FFF9F8; color: #9B382C; font-size: 10px; }
        .editor-issues ul { margin: 6px 0; padding: 0; list-style: none; }
        .editor-issues li + li { border-top: 1px solid #F0D8D4; }
        .editor-issue { display: flex; align-items: flex-start; gap: 8px; padding: 8px 0; line-height: 1.45; }
        .editor-issue input[type="checkbox"] { width: 16px; height: 16px; min-height: 16px; flex: 0 0 16px; margin: 2px 0 0; padding: 0; accent-color: var(--green); }
        .editor-issue-text { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .editor-issue-label { display: block; font-weight: 750; }
        .allocation-summary { grid-column: 1 / -1; display: grid; gap: 4px; padding: 9px 10px; border: 1px solid var(--line); border-radius: 8px; background: #F7F9F7; color: var(--muted); font-size: 10px; line-height: 1.45; }
        .allocation-summary strong { color: var(--ink); }
        .allocation-placement-list { display: grid; gap: 3px; margin-top: 4px; padding-top: 6px; border-top: 1px solid var(--line); }
        .allocation-placement-list > strong { color: var(--ink); }
        .allocation-placement-row { overflow-wrap: anywhere; }
        .allocation-placement-list { display: grid; gap: 3px; margin-top: 4px; padding-top: 6px; border-top: 1px solid var(--line); }
        .allocation-placement-list > strong { color: var(--ink); }
        .allocation-placement-row { overflow-wrap: anywhere; }
        .allocation-error:not([hidden]) { grid-column: 1 / -1; margin: 0; padding: 7px 9px; border: 1px solid #F0D8D4; border-radius: 7px; background: #FFF9F8; color: #9B382C; font-size: 10px; line-height: 1.4; }
        .lesson-tools { display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-top: 5px; }
        summary { color: var(--green); font-size: 10px; font-weight: 750; cursor: pointer; }
        .lesson-editor-trigger { padding: 0; border: 0; background: transparent; color: var(--green); font-size: 10px; font-weight: 750; text-align: left; cursor: pointer; }
        .lesson-editor-dialog { width: min(760px, calc(100vw - 24px)); max-width: 760px; max-height: 90vh; padding: 0; border: 1px solid var(--line); border-radius: 14px; background: var(--paper); color: var(--ink); box-shadow: 0 18px 60px rgb(23 41 35 / 24%); }
        .lesson-editor-dialog::backdrop { background: rgb(15 27 21 / 48%); }
        .lesson-editor-dialog-header { position: sticky; top: 0; z-index: 1; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 13px 16px; border-bottom: 1px solid var(--line); background: var(--paper); }
        .lesson-editor-dialog-header strong { font-size: 14px; }
        .lesson-editor-dialog-header .button { min-height: 31px; }
        .lesson-editor-content { max-height: calc(90vh - 120px); overflow: auto; padding: 14px 16px 18px; }
        .lesson-editor-actions { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 8px; padding: 12px 16px; border-top: 1px solid var(--line); background: var(--paper); }
        .lesson-editor-actions form { margin: 0 auto 0 0; }
        .lesson-editor-actions .pool-action { color: #a33; }
        .lesson-editor-dialog .edit-form { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .lesson-editor-dialog .editor-time-range { grid-column: 1 / -1; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
        .lesson-editor-dialog .edit-form label.span,
        .lesson-editor-dialog .allocation-summary,
        .lesson-editor-dialog .allocation-error,
        .lesson-editor-dialog .edit-form > button { grid-column: 1 / -1; }
        .lesson-editor-dialog [data-coverage-teacher-field][hidden] { display: none !important; }
        .lesson-editor-dialog .edit-form textarea { min-height: 66px; padding: 7px; }
        .lesson-editor-dialog .lesson-special-details { display: grid; gap: 3px; margin: 0 0 12px; padding: 10px; border-radius: 8px; background: #f6f8f6; }
        .allocation-fields-group { display: grid; gap: 8px; padding: 10px; border: 1px solid var(--line); border-radius: 9px; background: #FBFCFB; }
        .allocation-fields-group > strong { font-size: 11px; }
        .allocation-fields-group label { margin: 0; font-size: 10px; }
        .coverage-hours-grid, .coverage-teacher-grid { display: grid; gap: 8px; }
        .coverage-hours-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .coverage-teacher-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .locked { color: var(--orange); font-size: 10px; font-weight: 750; }
        details { margin-top: 7px; }
        .edit-form { display: grid; gap: 7px; margin-top: 8px; padding-top: 8px; border-top: 1px solid #dfe9e2; }
        .edit-form label { margin: 0; font-size: 10px; }
        .edit-form select, .edit-form input, .edit-form textarea { min-height: 32px; padding: 0 7px; font-size: 11px; }
        .edit-form .button { min-height: 31px; padding: 0 8px; font-size: 11px; }
        .coverage-allocation-table { width: 100%; min-width: 0; border-collapse: collapse; table-layout: fixed; font-size: 10px; }
        .coverage-allocation-table th, .coverage-allocation-table td { padding: 3px 2px; }
        .coverage-allocation-table th:first-child { width: 28%; }
        .coverage-allocation-table th:not(:first-child) { width: 24%; text-align: center; }
        .coverage-allocation-table input { width: 100%; min-width: 42px; min-height: 38px; padding: 4px; text-align: center; font-size: 12px; }
        .lesson-teachers > span { display: block; }
        .check { display: flex; align-items: center; gap: 6px; color: var(--muted); font-size: 10px; }
        .check input { width: 14px; min-height: 14px; }
        .empty-cell { display: grid; min-height: 88px; place-items: center; color: #a2ada6; font-size: 11px; }
        .empty-state { padding: 48px 20px; text-align: center; }
        .empty-state .symbol { font-size: 30px; }
        .empty-state h2 { margin: 8px 0; font-size: 17px; }
        .empty-state p { margin: 0 auto; max-width: 400px; color: var(--muted); }
        .schedule-actions { padding: 0 14px 12px; }
        .schedule-notes { display: grid; gap: 12px; padding: 0 14px 14px; }
        .schedule-pool { position: sticky; top: 12px; display: flex; min-width: 0; max-height: calc(100vh - 24px); flex-direction: column; overflow: hidden; }
        .pool-collapsible { display: flex; min-height: 0; flex: 1; flex-direction: column; overflow: hidden; }
        .schedule-pool-head { padding: 11px; border-bottom: 1px solid var(--line); background: #F6F9F7; }
        .schedule-pool-head strong { display: block; font-size: 12px; }
        .pool-head-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
        .pool-head-row .button { min-height: 29px; padding: 0 8px; font-size: 10px; }
        .schedule-pool-head .week-caption { display: block; margin-top: 5px; font-size: 10px; }
        .pool-filters { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 10px; margin: 0; padding: 12px 8px 10px; }
        .pool-filters .ui-field { display: grid; min-width: 0; align-content: start; gap: 4px; margin: 0; font-size: 10px; }
        .pool-filters input, .pool-filters select { width: 100%; min-width: 0; min-height: 38px; padding: 0 9px; font-size: 10px; }
        .pool-filters .pool-search { grid-column: 1 / -1; }
        .schedule-pool-list { min-height: 0; flex: 1; overflow: auto; overscroll-behavior: contain; padding: 8px; }
        .schedule-pool-list.over { background:var(--green-soft); }
        .pool-entry { cursor:grab; }
        .pool-entry .remaining-hours { color:var(--green); font-weight:750; }
        .pool-count { display:inline-grid; min-width:20px; height:20px; place-items:center; margin-left:4px; border-radius:20px; background:#EAF2ED; color:var(--green); font-size:10px; }
        .pool-balance { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 4px; margin-top: 7px; padding-top: 6px; border-top: 1px solid #E1E9E4; }
        .pool-balance span { color: var(--muted); font-size: 9px; }
        .pool-balance strong { display: block; color: var(--ink); font-size: 10px; }
        .pool-coverage-table { width: 100%; min-width: 0; margin-top: 7px; border-collapse: collapse; border-spacing: 0; table-layout: auto; font-size: 9px; }
        .pool-coverage-table th { width: auto; padding: 3px 4px; color: var(--muted); font-size: 8px; text-align: right; text-transform: none; letter-spacing: 0; }
        .pool-coverage-table th:first-child { text-align: left; }
        .pool-coverage-table td { padding: 3px 4px; border-top: 1px solid #E1E9E4; color: var(--muted); font-size: 9px; text-align: right; white-space: nowrap; }
        .pool-coverage-table td:first-child { font-weight: 650; text-align: left; }
        .pool-cycle { margin-top: 4px; color: var(--muted); font-size: 9px; }
        .readiness { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 7px; padding: 9px 14px; border-bottom: 1px solid var(--line); background: #FBFCFB; }
        .readiness-item { min-width: 0; padding: 7px 9px; border: 1px solid var(--line); border-radius: 8px; background: var(--paper); }
        .readiness-item span { display: block; color: var(--muted); font-size: 9px; }
        .readiness-item strong { display: block; margin-top: 2px; color: var(--ink); font-size: 13px; }
        .readiness-item.is-warning strong { color: #983C31; }
        .notice { margin: 0 0 12px; padding: 11px 14px; border: 1px solid #cfe3d7; border-radius: 9px; background: #f0f7f2; color: #1d513c; }
        .notice.warning { border-color: #ebd4b9; background: #fff7ed; color: #80501d; }
        .notice ul { margin: 8px 0 0; padding-left: 19px; }
        .error { margin-top: 10px; color: #ae3426; font-size: 12px; }
        #drag-message:not(:empty) { position: fixed; z-index: 1000; right: 20px; bottom: 20px; max-width: min(600px, calc(100vw - 40px)); max-height: 40vh; overflow: auto; padding: 12px 16px; border: 1px solid #e1aaa3; border-radius: 8px; background: #fff9f8; box-shadow: 0 4px 18px #0002; color: #8c241b; font-size: 14px; }
        .mobile-note { display: none; padding: 0 14px 10px; color: var(--muted); font-size: 10px; }
        .export-menu { position: relative; }
        .export-menu > summary { display: inline-flex; min-height: 38px; align-items: center; padding: 0 12px; border: 1px solid var(--line); border-radius: 9px; background: var(--paper); }
        .export-menu[open] .export-actions { position: absolute; z-index: 5; top: calc(100% + 5px); right: 0; display: grid; min-width: 150px; gap: 4px; padding: 6px; border: 1px solid var(--line); border-radius: 9px; background: white; box-shadow: 0 8px 22px rgb(23 41 35 / 12%); }
        .export-actions .button { justify-content: flex-start; border: 0; font-size: 11px; }
        .schedule-admin[data-card-view="standard"] .lesson-compact,
        .schedule-admin[data-card-view="detailed"] .lesson-compact,
        .schedule-admin[data-card-view="public"] .lesson-compact { display: none; }
        .schedule-admin[data-card-view="public"] .layout { grid-template-columns: minmax(0, 1fr); }
        .schedule-admin[data-card-view="public"] .topbar,
        .schedule-admin[data-card-view="public"] > .heading,
        .schedule-admin[data-card-view="public"] > .filters { display: none; }
        .schedule-admin[data-card-view="public"] .public-cell { min-height: 100px; padding: 5px; border: 1px solid #edf1ed; border-radius: 10px; background: #fbfcfb; }
        .schedule-admin[data-card-view="public"] .lesson { padding: 9px; border: 1px solid #dfe9e2; border-left: 5px solid var(--teacher-color,#F3F6F4); border-radius: 8px; }
        .schedule-admin[data-card-view="public"] .lesson .lesson-title { font-size: 12px; }
        .schedule-admin[data-card-view="public"] .lesson-meta { font-size: 10px; }
        .schedule-admin[data-card-view="detailed"] .lesson { padding: 9px; }
        .schedule-admin[data-card-view="detailed"] .lesson .lesson-title { font-size: 12px; }
        .schedule-admin[data-card-view="detailed"] .lesson-meta { font-size: 10px; }
        .schedule-admin[data-card-view="detailed"] .lesson-compact { font-size: 10px; }
        .schedule-pool.is-collapsed { align-items: center; }
        .schedule-pool.is-collapsed .pool-collapsible { display: none; }
        .schedule-pool.is-collapsed .schedule-pool-head { padding: 8px; }
        .schedule-pool.is-collapsed .pool-head-row { flex-direction: column; }
        .schedule-pool.is-collapsed .pool-head-row strong { writing-mode: vertical-rl; }
        @media (max-width: 1100px) {
            .layout, .layout.pool-collapsed { grid-template-columns: minmax(0, 1fr); }
            .schedule-pool { position: sticky; top: 8px; max-height: 48vh; }
            .schedule-pool.is-collapsed .pool-head-row { flex-direction: row; }
            .schedule-pool.is-collapsed .pool-head-row strong { writing-mode: initial; }
            .schedule-pool.is-collapsed .schedule-pool-head .week-caption { display: none; }
        }
        @media (max-width: 700px) {
            .shell { padding: 12px 9px 24px; }
            .topbar { margin-bottom: 12px; }
            .toplinks { gap: 8px; font-size: 11px; }
            .brand span:last-child { display: none; }
            .heading { align-items: flex-start; flex-direction: column; gap: 8px; }
            .filters form { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .filters .filter-status { grid-column: 1 / -1; }
            .filter-button { grid-column: 1 / -1; }
            .schedule-head { align-items: flex-start; flex-direction: column; }
            .schedule-toolbar { align-items: flex-start; flex-direction: column; }
            .readiness { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .readiness-item:last-child { grid-column: 1 / -1; }
            .mobile-note { display: block; }
            .pool-filters { grid-template-columns: minmax(0, 1fr); }
            .pool-filters .pool-search { grid-column: 1; }
            .lesson-editor-dialog .edit-form { grid-template-columns: minmax(0, 1fr); }
            .coverage-hours-grid, .coverage-teacher-grid { grid-template-columns: minmax(0, 1fr); }
            .curriculum-subject-editor-form { grid-template-columns: minmax(0, 1fr); }
            .curriculum-subject-editor-form .span { grid-column: 1; }
        }
        @media print {
            body { background: white; }
            .shell { max-width: none; padding: 0; }
            .topbar, .heading, .filters, .lesson-tools, .mobile-note, .schedule-pool, .schedule-toolbar, .lesson-view-tools { display: none !important; }
            .layout { display: block; }
            .panel { border: 0; box-shadow: none; }
            .schedule-head { padding: 0 0 10px; }
            .grid-wrap { overflow: visible; padding: 0; }
            table { min-width: 0; border-spacing: 3px; }
            .dropzone, .block-label { min-height: 76px; }
        }
    </style>
</head>
<body>
    <div class="shell schedule-admin" data-card-view="{{ $cardView }}">
        <header class="topbar">
            <a class="brand" href="{{ route('schedules.index') }}">
                <span class="mark">Ф</span>
                <span>ФИИ · Учебно разписание</span>
            </a>
            <nav class="toplinks" aria-label="Основна навигация">
                <a href="{{ route('catalog.index') }}">Учебни данни</a>
                <span>{{ auth()->user()->name }}</span>
                <a href="{{ route('profile.edit') }}">Профил</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit">Изход</button>
                </form>
            </nav>
        </header>

        <section class="heading">
            <div>
                <div class="eyebrow">Планиране · 3-седмичен цикъл</div>
                <h1>Разписание</h1>
            </div>
            @if($selectedGroup && $cardView !== 'public')
                <div class="actions">
                    <x-ui.button href="{{ route('schedules.history', ['group' => $selectedGroup->id, 'academic_year' => $academicYear, 'semester_type' => $semesterType]) }}">История и сравнение</x-ui.button>
                    <details class="export-menu">
                        <summary>Експорт и печат</summary>
                        <div class="export-actions">
                            <a class="button" href="{{ route('schedules.export-csv', ['group' => $selectedGroup->id, 'academic_year' => $academicYear, 'semester_type' => $semesterType]) }}">Изтегли CSV</a>
                            <a class="button" href="{{ route('schedules.export-pdf', ['group' => $selectedGroup->id, 'academic_year' => $academicYear, 'semester_type' => $semesterType]) }}">Експорт PDF</a>
                            <button class="button" type="button" onclick="window.print()">Печат</button>
                        </div>
                    </details>
                </div>
            @endif
        </section>

        @unless($cardView === 'public')
        @if(session('status'))
            <x-ui.notice>{{ session('status') }}</x-ui.notice>
        @endif
        @if($scheduleEntryWarnings !== [])
            <x-ui.notice variant="warning">
                <strong>Занятието е запазено с предупреждения</strong>
                <ul>
                    @foreach($scheduleEntryWarnings as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </x-ui.notice>
        @endif
        @if($errors->any())
            <x-ui.notice variant="warning">{{ $errors->first() }}</x-ui.notice>
        @endif
        @if(session('schedule_refresh_warnings'))
            <x-ui.notice variant="warning">
                <details class="refresh-warning-details">
                    <summary><strong>Конфликти и несъответствия (блоковете не са местени между дни и части на деня)</strong></summary>
                    <ul>
                        @foreach(session('schedule_refresh_warnings') as $warning)
                            <li>{{ $warning }}</li>
                        @endforeach
                    </ul>
                </details>
            </x-ui.notice>
        @endif
        @if($scheduleTested)
            <x-ui.notice :variant="count($scheduleTestWarnings) ? 'warning' : 'info'">
                <strong>{{ count($scheduleTestWarnings) ? 'Забележки и препоръки от проверката' : 'Проверката е успешна' }}</strong>
                @if(count($scheduleTestWarnings))
                <p>Потвърдените изключения остават видими и тук. Статусът им се проверява в редакцията на съответния блок.</p>
                <ul>
                    @foreach($scheduleTestWarnings as $warning)
                        <li><strong>{{ $warning['subject'] }}</strong> — {{ $warning['reason'] }} {{ $warning['suggestion'] }}</li>
                    @endforeach
                </ul>
                @endif
            </x-ui.notice>
        @endif
        @endunless

        <x-ui.filter-bar class="panel filters">
            <form method="GET" action="{{ route('schedules.index') }}">
                <input type="hidden" name="week_view" value="{{ $weekView }}">
                <input type="hidden" name="card_view" value="{{ $cardView }}">
                <input type="hidden" name="cycle_week" value="{{ $cycleWeek }}">
                <x-ui.field label="Учебна година" for="academic_year">
                    <select id="academic_year" name="academic_year" onchange="this.form.submit()">
                        @foreach($academicYearOptions as $academicYearOption)
                            <option value="{{ $academicYearOption }}" @selected($academicYear === $academicYearOption)>{{ $academicYearOption }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Семестър" for="semester_type">
                    <select id="semester_type" name="semester_type" onchange="this.form.submit()">
                        <option value="winter" @selected($semesterType === 'winter')>Зимен</option>
                        <option value="summer" @selected($semesterType === 'summer')>Летен</option>
                    </select>
                </x-ui.field>
                <x-ui.field label="Курс" for="course_year">
                    <select id="course_year" name="course_year" onchange="this.form.submit()">
                        @foreach($courseYearOptions as $courseYearOption)
                            <option value="{{ $courseYearOption }}" @selected($courseYear === $courseYearOption)>{{ $courseYearOption }}{{ $courseYearOption === 1 ? '-ви' : ($courseYearOption === 2 ? '-ри' : '-ти') }} курс</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Специалност и група" for="group_id">
                    <select id="group_id" name="group_id" onchange="this.form.submit()">
                        @foreach($groups->groupBy(fn ($group): string => $group->specialty_id.'|'.($group->curriculum_version_id ?? 'none')) as $specialtyGroups)
                            @foreach($specialtyGroups as $group)
                                <option value="{{ $group->id }}" @selected($selectedGroup?->id === $group->id)>
                                    {{ $group->specialty->name }}{{ $specialtyGroups->count() > 1 && $group->group_name !== null ? ' - група '.$group->group_name : '' }}
                                </option>
                            @endforeach
                        @endforeach
                    </select>
                </x-ui.field>
                <span class="filter-status"><strong>{{ $semesterType === 'winter' ? 'Зима ' : 'Лято ' }}{{ $academicYear }}</strong> · {{ match($selectedTermStatus) { 'current' => 'текущ', 'planning' => 'планиране', 'archived' => 'архив', default => 'преглед' } }}</span>
                <button class="button primary filter-button" type="submit">Приложи</button>
            </form>
        </x-ui.filter-bar>

        @if($selectedGroup && $cardView !== 'public')
            <div class="curriculum-meta">
                <span><strong>Учебен план:</strong> {{ $selectedGroup->curriculumVersion?->name ?? 'Няма зададен план' }}</span>
                <span>{{ $selectedGroup->student_count }} студенти</span>
                @if($isHistoricalAcademicYear)
                    <x-ui.status>Архивен преглед</x-ui.status>
                @endif
                <details>
                    <summary>Баланс на часовете по плана</summary>
                    <ul>
                        @forelse($curriculumSubjects as $curriculumSubject)
                            @php
                                $hourValues = $curriculumSubject->hourValues();
                                $balance = $workloadBalances->get($curriculumSubject->subject_id);
                                $scheduledSemesterHours = $balance['scheduled'] ?? 0;
                                $plannedSemesterHours = $balance['required'] ?? 0;
                            @endphp
                            <li>
                                {{ $curriculumSubject->subject->name }} · АЗ {{ $hourValues['auditorium_hours'] }} · Л {{ $hourValues['lecture_hours'] }} · У {{ $hourValues['exercise_hours'] }} · самоподготовка {{ $hourValues['self_study_hours'] }} ч. · общо по план {{ $plannedSemesterHours }} ч. · поставени за целия семестър {{ $scheduledSemesterHours }} ч. · остават {{ $balance['remaining'] ?? 0 }} ч.
                                · Л в графика за семестъра {{ $balance['lecture_scheduled'] ?? 0 }}/{{ $hourValues['lecture_hours'] }} ч. (остават {{ $balance['lecture_remaining'] ?? 0 }}, превишение {{ $balance['lecture_excess'] ?? 0 }})
                                · У в графика за семестъра {{ $balance['exercise_scheduled'] ?? 0 }}/{{ $hourValues['exercise_hours'] }} ч. (остават {{ $balance['exercise_remaining'] ?? 0 }}, превишение {{ $balance['exercise_excess'] ?? 0 }})
                                @if(($balance['excess'] ?? 0) > 0) · общо превишение {{ $balance['excess'] }} ч.@endif
                            </li>
                        @empty
                            <li>Няма дисциплини за избрания курс и семестър.</li>
                        @endforelse
                    </ul>
                </details>
            </div>
        @endif

        <div class="layout" id="schedule-layout">
            <section class="panel schedule" aria-label="Седмично разписание">
                <div class="schedule-head">
                    <div>
                        <h2 class="panel-title">
                            {{ $selectedGroup ? $selectedGroup->specialty->name.' · '.$selectedGroup->display_name : 'Изберете курс' }}
                        </h2>
                        <div class="week-caption">{{ $academicYear }} · {{ $semesterNo }}. семестър · {{ $semesterType === 'winter' ? 'зимен' : 'летен' }} · {{ $cardView === 'public' ? 'седмица '.$cycleWeek : ($weekView === 'cycle' ? '3-седмичен цикъл' : 'седмица '.$weekView) }}</div>
                    </div>
                </div>

                @if($selectedGroup)
                    <div class="schedule-toolbar">
                        <nav class="view-switch" aria-label="{{ $cardView === 'public' ? 'Седмица от цикъла' : 'Изглед на седмиците' }}">
                            @if($cardView !== 'public')
                                <a href="{{ route('schedules.index', array_merge(request()->query(), ['week_view' => 'cycle'])) }}" aria-current="{{ $weekView === 'cycle' ? 'page' : 'false' }}">Целият цикъл</a>
                            @endif
                            @foreach([1, 2, 3] as $weekOption)
                                <a href="{{ route('schedules.index', array_merge(request()->query(), ['week_view' => (string) $weekOption, 'cycle_week' => $weekOption])) }}" aria-current="{{ ($cardView === 'public' ? $cycleWeek === $weekOption : $weekView === (string) $weekOption) ? 'page' : 'false' }}">Седмица {{ $weekOption }}</a>
                            @endforeach
                        </nav>
                        <nav class="view-switch" aria-label="Изглед на занятията">
                            @foreach(['public' => 'Публичен', 'standard' => 'Стандартен', 'detailed' => 'Подробен'] as $viewKey => $viewLabel)
                                <a href="{{ route('schedules.index', array_merge(request()->query(), ['card_view' => $viewKey])) }}" aria-current="{{ $cardView === $viewKey ? 'page' : 'false' }}">{{ $viewLabel }}</a>
                            @endforeach
                        </nav>
                    </div>
                    @if($cardView === 'public' && filled($note))
                        <x-ui.notice style="margin:10px 14px 0">{{ $note }}</x-ui.notice>
                    @endif
                    @unless($cardView === 'public')
                    <div class="readiness" aria-label="Готовност на хорариума">
                        <div class="readiness-item"><span>Необходим хорариум</span><strong>{{ $workloadSummary['required'] }} ч.</strong></div>
                        <div class="readiness-item"><span>Поставени за целия семестър</span><strong>{{ $workloadSummary['scheduled'] }} ч.</strong></div>
                        <div class="readiness-item"><span>Оставащи в пула</span><strong>{{ $workloadSummary['pooled'] }} ч.</strong></div>
                        <div class="readiness-item"><span>Непокрито</span><strong>{{ $workloadSummary['remaining'] }} ч.</strong></div>
                        <div class="readiness-item {{ $workloadSummary['excess'] > 0 ? 'is-warning' : '' }}"><span>Превишение</span><strong>{{ $workloadSummary['excess'] }} ч.</strong></div>
                    </div>
                    @endunless
                    @if($isHistoricalAcademicYear && $cardView !== 'public')
                        <x-ui.notice style="margin:10px 14px 0">Архивно разписание — прегледът и износът са достъпни, редактирането е изключено.</x-ui.notice>
                    @endif
                    @unless($isHistoricalAcademicYear || $cardView === 'public')
                        <div class="mobile-note">Плъзнете занятие към ден и част от деня. От „Подробности и редакция“ променете часа, преподавателя, залата или заключването.</div>
                    @endunless
                    @foreach($weeksToShow as $week)
                    <section class="week-schedule" aria-label="Разписание за седмица {{ $week }}">
                    @if($weekView === 'cycle')<h3 class="week-title">Седмица {{ $week }}</h3>@endif
                    <x-ui.table-wrap class="grid-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Част от деня</th>
                                    @foreach($weekdays as $day)
                                        <th>{{ $day }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($dayParts as $part)
                                    <tr>
                                        <td>
                                            <div class="block-label">
                                                <strong>{{ $part['label'] }}</strong>
                                            </div>
                                        </td>
                                        @foreach($weekdays as $dayNo => $day)
                                            @php
                                                $cellEntries = $entries->filter(function ($entry) use ($dayNo, $part, $week) {
                                                    return $entry->cycle_week === $week
                                                        && $entry->weekday_no === $dayNo
                                                        && $entry->displayDayPart() === $part['key'];
                                                });
                                            @endphp
                                            <td class="{{ $cardView === 'public' ? 'public-cell' : 'dropzone' }}"
                                                @unless($cardView === 'public')
                                                    data-drop-week="{{ $week }}" data-drop-day="{{ $dayNo }}" data-drop-part="{{ $part['key'] }}"
                                                @endunless>
                                                @forelse($cellEntries as $entry)
                                                    @php
                                                        $blockEntries = $entry->getRelation('blockEntries');
                                                        $displayStartTime = $entry->display_start_time;
                                                        $displayEndTime = $entry->display_end_time;
                                                        $displayDurationHours = $entry->display_duration_hours;
                                                        $displayLocked = $entry->display_locked;
                                                        $displayCoverageHours = $entry->display_coverage_hours;
                                                        $displayCoverageSummary = collect([
                                                            'lecture' => 'Лекции',
                                                            'exercise' => 'Упражнения',
                                                            'self_study' => 'Самоподготовка',
                                                        ])->filter(fn (string $label, string $type): bool => $displayCoverageHours[$type] > 0)
                                                            ->map(fn (string $label, string $type): string => $label.': '.$displayCoverageHours[$type].' ч.')
                                                            ->values();
                                                        $displayCoverageType = collect($displayCoverageHours)
                                                            ->filter(fn (int $hours): bool => $hours > 0)
                                                            ->keys();
                                                        $displayCoverageType = $displayCoverageType->count() === 1
                                                            ? $displayCoverageType->first()
                                                            : null;
                                                        $entryCoverageType = match ($entry->coverage_type) {
                                                            'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
                                                            'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
                                                            'Самоподготовка', 'самоподготовка' => 'self_study',
                                                            default => $entry->coverage_type,
                                                        };
                                                        $teacherNamesKey = ($entry->student_flow_id !== null
                                                            ? 'flow:'.$entry->student_flow_id
                                                            : 'group:'.$entry->group_id).':'.$entry->subject_id;
                                                        $allocationCoverageType = fn (?string $coverageType): ?string => match ($coverageType) {
                                                            'lecture', 'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
                                                            'exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
                                                            'self_study', 'Самоподготовка', 'самоподготовка' => 'self_study',
                                                            null => 'lecture',
                                                            default => null,
                                                        };
                                                        $allocationScopeEntries = $allEntries->where('group_id', $entry->group_id);
                                                        $coverageAllocationEntries = $entry->coverage_allocation_id !== null
                                                            ? $blockEntries
                                                            : collect([$entry]);
                                                        $allocationTotalHours = (int) $coverageAllocationEntries->sum('duration_hours');
                                                        $allocationHoursByType = ['lecture' => 0, 'exercise' => 0, 'self_study' => 0];
                                                        foreach ($coverageAllocationEntries as $allocationEntry) {
                                                            $currentAllocationCoverageType = $allocationCoverageType($allocationEntry->coverage_type);
                                                            if ($currentAllocationCoverageType !== null) {
                                                                $allocationHoursByType[$currentAllocationCoverageType] += (int) $allocationEntry->duration_hours;
                                                            }
                                                        }
                                                        $subjectWorkloadBalance = $entry->subject_id
                                                            ? $workloadBalances->get($entry->subject_id)
                                                            : null;
                                                        $coveragePlacementLabels = [
                                                            'lecture' => 'Лекции',
                                                            'exercise' => 'Упражнения',
                                                            'self_study' => 'Самоподготовка',
                                                        ];
                                                        $coveragePlacementDetails = $subjectWorkloadBalance
                                                            ? collect($coveragePlacementLabels)
                                                                ->map(function (string $label, string $type) use ($entries, $entry, $weekdays, $academicTerm): \Illuminate\Support\Collection {
                                                                    return $entries
                                                                        ->filter(fn ($scheduleBlock): bool => $scheduleBlock->subject_id === $entry->subject_id
                                                                            && ($scheduleBlock->display_coverage_hours[$type] ?? 0) > 0)
                                                                        ->map(function ($scheduleBlock) use ($type, $weekdays, $academicTerm): array {
                                                                            $hoursPerOccurrence = (int) $scheduleBlock->display_coverage_hours[$type];
                                                                            $occurrences = $scheduleBlock->occurs_on !== null
                                                                                ? 1
                                                                                : max(1, (int) ($academicTerm?->cycleOccurrences((int) $scheduleBlock->cycle_week) ?? 5));

                                                                            return [
                                                                                'location' => $scheduleBlock->occurs_on !== null
                                                                                    ? $scheduleBlock->occurs_on->format('d.m.Y')
                                                                                    : 'Седмица '.$scheduleBlock->cycle_week.', '.$weekdays[$scheduleBlock->weekday_no],
                                                                                'start' => substr($scheduleBlock->display_start_time, 0, 5),
                                                                                'end' => substr($scheduleBlock->display_end_time, 0, 5),
                                                                                'hours_per_occurrence' => $hoursPerOccurrence,
                                                                                'occurrences' => $occurrences,
                                                                                'semester_hours' => $hoursPerOccurrence * $occurrences,
                                                                            ];
                                                                        });
                                                                })
                                                                ->filter(fn (\Illuminate\Support\Collection $placements, string $type): bool => ($subjectWorkloadBalance[$type] ?? 0) > 0 || $placements->isNotEmpty())
                                                            : collect();
                                                        $allocationOccurrences = $entry->occurs_on !== null
                                                            ? 1
                                                            : ($academicTerm?->cycleOccurrences((int) $entry->cycle_week) ?? 5);
                                                        $formatAllocationHours = fn (float|int $hours): string => rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
                                                        $allocationTeacherEntries = $coverageAllocationEntries;
                                                        $allocationLectureTeacherId = $allocationTeacherEntries
                                                            ->first(fn ($candidate): bool => $allocationCoverageType($candidate->coverage_type) === 'lecture')
                                                            ?->teacher_id ?? $allocationScopeEntries
                                                                ->first(fn ($candidate): bool => $candidate->subject_id === $entry->subject_id
                                                                    && $candidate->student_flow_id === $entry->student_flow_id
                                                                    && $allocationCoverageType($candidate->coverage_type) === 'lecture')
                                                                ?->teacher_id;
                                                        $allocationExerciseTeacherId = $allocationTeacherEntries
                                                            ->first(fn ($candidate): bool => $allocationCoverageType($candidate->coverage_type) === 'exercise')
                                                            ?->teacher_id ?? $allocationScopeEntries
                                                                ->first(fn ($candidate): bool => $candidate->subject_id === $entry->subject_id
                                                                    && $candidate->student_flow_id === $entry->student_flow_id
                                                                    && $allocationCoverageType($candidate->coverage_type) === 'exercise')
                                                                ?->teacher_id;
                                                        $allocationOtherLectureHours = $subjectWorkloadBalance
                                                            ? max(0, $subjectWorkloadBalance['lecture_scheduled'] - ($entry->is_in_pool ? 0 : $allocationHoursByType['lecture'] * $allocationOccurrences))
                                                            : 0;
                                                        $allocationOtherExerciseHours = $subjectWorkloadBalance
                                                            ? max(0, $subjectWorkloadBalance['exercise_scheduled'] - ($entry->is_in_pool ? 0 : $allocationHoursByType['exercise'] * $allocationOccurrences))
                                                            : 0;
                                                        $allocationMaxLectureHours = $subjectWorkloadBalance
                                                            ? (int) floor(max(0, $subjectWorkloadBalance['lecture'] - $allocationOtherLectureHours) / max(1, $allocationOccurrences))
                                                            : $allocationTotalHours;
                                                        $allocationMaxExerciseHours = $subjectWorkloadBalance
                                                            ? (int) floor(max(0, $subjectWorkloadBalance['exercise'] - $allocationOtherExerciseHours) / max(1, $allocationOccurrences))
                                                            : $allocationTotalHours;
                                                        $subjectTeacherNames = $teacherNamesBySubject[$teacherNamesKey] ?? [];
                                                        if ($subjectTeacherNames === [] && $entry->teacher) {
                                                            $coverageLabel = $entryCoverageType === 'lecture' ? 'Лекции: ' : ($entryCoverageType === 'exercise' ? 'Упражнения: ' : '');
                                                            $subjectTeacherNames[] = $coverageLabel.$entry->teacher->scheduleName();
                                                        }
                                                        $entryIssues = $blockReviewIssuesById->get($entry->id, []);
                                                        $pendingConflicts = collect($entryIssues)->where('confirmed', false)->where('severity', 'conflict')->count();
                                                        $pendingWarnings = collect($entryIssues)->where('confirmed', false)->where('severity', 'warning')->count();
                                                        $confirmedIssues = collect($entryIssues)->where('confirmed', true)->count();
                                                        $leadTeacher = $leadTeacherBySubject[$teacherNamesKey] ?? $entry->teacher;
                                                        $leadTeacherColor = $leadTeacher?->color ?? '#F3F6F4';
                                                        $reopenEditor = (string) old('editor_entry_id') === (string) $entry->id && $errors->any();
                                                        $editorValue = fn (string $name, mixed $default): mixed => $reopenEditor ? old($name, $default) : $default;
                                                    @endphp
                                                    <x-ui.lesson-card class="lesson {{ $entry->student_flow_id ? 'flow-entry' : '' }}"
                                                                      style="--teacher-color: {{ $leadTeacherColor }}; --teacher-color-soft: {{ $leadTeacherColor }}1A"
                                                                      draggable="{{ $cardView === 'public' || $isHistoricalAcademicYear || $displayLocked ? 'false' : 'true' }}"
                                                                      data-entry-id="{{ $entry->id }}"
                                                                      data-update-url="{{ route('schedules.update', $entry) }}"
                                                                      data-start-time="{{ substr($displayStartTime, 0, 5) }}"
                                                                      data-end-time="{{ substr($displayEndTime, 0, 5) }}"
                                                                      data-duration-hours="{{ $displayDurationHours }}"
                                                                      data-day-part="{{ $entry->displayDayPart() }}"
                                                                      data-occurs-on="{{ $entry->occurs_on?->format('Y-m-d') ?? '' }}"
                                                                      data-coverage-type="{{ $displayCoverageType ?? '' }}"
                                                                      data-student-flow-id="{{ $entry->student_flow_id ?? '' }}"
                                                                      data-teacher-id="{{ $entry->teacher_id ?? '' }}"
                                                                      data-room-id="{{ $entry->room_id ?? '' }}"
                                                                      data-locked="{{ $displayLocked ? '1' : '0' }}">
                                                        <span class="lesson-title">{{ $entry->subject?->name ?? $entry->custom_subject_name }}</span>
                                                        <span class="lesson-time">
                                                            {{ substr($displayStartTime, 0, 5) }}–{{ substr($displayEndTime, 0, 5) }}
                                                            · {{ $displayDurationHours }} уч. ч.
                                                            · {{ $entry->room?->name ?? 'Без зала' }}
                                                        </span>
                                                        @if($displayCoverageSummary->isNotEmpty())
                                                            <span class="lesson-meta">{{ $displayCoverageSummary->join(' · ') }}</span>
                                                        @endif
                                                        @if($cardView === 'public')
                                                            <span class="lesson-meta">
                                                                @if($subjectTeacherNames !== []){{ implode(', ', $subjectTeacherNames) }}@endif
                                                            </span>
                                                            @if($entry->studentFlow)<span class="lesson-meta">Общ поток: {{ $flowDisplayNames[$entry->student_flow_id] ?? $entry->studentFlow->name }}</span>@endif
                                                            @if($entry->occurs_on)<span class="lesson-meta">Еднократно занятие · {{ $entry->occurs_on->format('d.m.Y') }}</span>@endif
                                                            @if($entry->note)<span class="lesson-meta">{{ $entry->note }}</span>@endif
                                                        @else
                                                            @if($entryCoverageType !== 'self_study' && $subjectTeacherNames !== [])
                                                                <div class="lesson-meta lesson-teachers">
                                                                    @foreach($subjectTeacherNames as $subjectTeacherName)
                                                                        <div>{{ $subjectTeacherName }}</div>
                                                                    @endforeach
                                                                </div>
                                                            @endif
                                                            @if($entry->studentFlow)
                                                                <span class="flow-marker">↔ ОБЩ ПОТОК · {{ $flowDisplayNames[$entry->student_flow_id] ?? $entry->studentFlow->name }}</span>
                                                            @endif
                                                        @if($pendingConflicts)
                                                            <x-ui.status variant="conflict" class="lesson-badge">Конфликт · {{ $pendingConflicts }}</x-ui.status>
                                                        @endif
                                                        @if($pendingWarnings)
                                                            <x-ui.status variant="conflict" class="lesson-badge">Предупреждение · {{ $pendingWarnings }}</x-ui.status>
                                                        @endif
                                                        @if($confirmedIssues)
                                                            <span class="lesson-meta">Потвърдени: {{ $confirmedIssues }}</span>
                                                        @endif
                                                        <div class="lesson-tools">
                                                            @if($displayLocked)<span class="locked">Заключено</span>@else<span class="week-caption">{{ $displayDurationHours }} ч.</span>@endif
                                                            <button class="lesson-editor-trigger" type="button" aria-haspopup="dialog" data-lesson-editor-trigger>
                                                                {{ $isHistoricalAcademicYear ? 'Подробности' : 'Подробности и редакция' }}
                                                            </button>
                                                            <dialog class="lesson-editor-dialog" aria-label="Подробности и редакция на занятие" @if($reopenEditor) data-reopen-editor @endif>
                                                                <header class="lesson-editor-dialog-header">
                                                                    <strong>{{ $entry->subject?->name ?? $entry->custom_subject_name }}</strong>
                                                                </header>
                                                                <div class="lesson-editor-content">
                                                                @unless($isHistoricalAcademicYear)
                                                                <form id="lesson-editor-{{ $entry->id }}" class="coverage-allocation-form" method="POST" action="{{ route('schedules.entries.save-editor', $entry) }}">
                                                                    @csrf
                                                                    @method('PATCH')
                                                                    <input type="hidden" name="editor_entry_id" value="{{ $entry->id }}">
                                                                    <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                                                                    <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                                                                    <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                                                                    <input type="hidden" name="course_year" value="{{ $courseYear }}">
                                                                    <input type="hidden" name="cycle_week" value="{{ $entry->cycle_week }}">
                                                                    <input type="hidden" name="week_view" value="{{ $weekView }}">
                                                                    <input type="hidden" name="card_view" value="{{ $cardView }}">
                                                                    <input type="hidden" name="day_part" value="{{ $entry->displayDayPart() }}">
                                                                @endunless
                                                                @if($reopenEditor)
                                                                    <div class="editor-issues" role="alert">
                                                                        <strong>Промените не са запазени.</strong>
                                                                        <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                                                                    </div>
                                                                @endif
                                                                @if($entryIssues !== [])
                                                                    <div class="editor-issues">
                                                                        <strong>Конфликти и предупреждения</strong>
                                                                        <p>Проверете всяка точка и потвърдете допустимите изключения. При промяна е необходима нова проверка.</p>
                                                                            <ul>
                                                                                @foreach($entryIssues as $issue)
                                                                                    @php
                                                                                        $issueChecked = $reopenEditor ? in_array($issue['fingerprint'], old('confirmed', []), true) : $issue['confirmed'];
                                                                                    @endphp
                                                                                    <li>
                                                                                        <input type="hidden" name="issues[]" value="{{ $issue['fingerprint'] }}">
                                                                                        <label class="editor-issue">
                                                                                            <input type="checkbox" name="confirmed[]" value="{{ $issue['fingerprint'] }}" @checked($issueChecked) @disabled($isHistoricalAcademicYear)>
                                                                                            <span class="editor-issue-text">
                                                                                                <span class="editor-issue-label">{{ $issue['severity'] === 'warning' ? 'Предупреждение' : 'Конфликт' }} · {{ $issueChecked ? 'Потвърдено' : 'Потвърждавам' }}</span>
                                                                                                {{ $issue['message'] }}
                                                                                            </span>
                                                                                        </label>
                                                                                    </li>
                                                                                @endforeach
                                                                            </ul>
                                                                    </div>
                                                                @endif
                                                                <div class="lesson-special-details">
                                                                    <span class="lesson-meta">{{ substr($displayStartTime, 0, 5) }}–{{ substr($displayEndTime, 0, 5) }} · {{ $displayDurationHours }} учебни часа</span>
                                                                    <span class="lesson-meta">{{ $entry->room?->name ?? 'Без зала' }} · {{ $subjectTeacherNames === [] ? 'Преподавател не е зададен' : implode(', ', $subjectTeacherNames) }}</span>
                                                                    @if($entry->studentFlow)<span class="lesson-meta">Общ поток: {{ $flowDisplayNames[$entry->student_flow_id] ?? $entry->studentFlow->name }}</span>@endif
                                                                    @if($entry->occurs_on)<span class="lesson-meta">Еднократно занятие · {{ $entry->occurs_on->format('d.m.Y') }}</span>@endif
                                                                    @if($entry->note)<span class="lesson-meta">Бележка: {{ $entry->note }}</span>@endif
                                                                </div>
                                                                @unless($isHistoricalAcademicYear)
                                                                <div class="edit-form">
                                                                    <div class="editor-time-range">
                                                                        <label>Начален час<input type="time" lang="en-GB" name="start_time" value="{{ $editorValue('start_time', substr($displayStartTime, 0, 5)) }}" required></label>
                                                                        <label>Краен час<input type="time" lang="en-GB" name="end_time" value="{{ $editorValue('end_time', substr($displayEndTime, 0, 5)) }}" required></label>
                                                                    </div>
                                                                    <label>Ден
                                                                        <select name="weekday_no" required>
                                                                            @foreach($weekdays as $weekdayNo => $weekdayName)
                                                                                <option value="{{ $weekdayNo }}" @selected((int) $editorValue('weekday_no', $entry->weekday_no) === $weekdayNo)>{{ $weekdayName }}</option>
                                                                            @endforeach
                                                                        </select>
                                                                    </label>
                                                                    <label>Общо учебни часове<input type="number" name="duration_hours" min="1" max="16" step="1" value="{{ $editorValue('duration_hours', $displayDurationHours) }}" required></label>
                                                                    <label>Еднократна дата<input type="date" name="occurs_on" value="{{ $editorValue('occurs_on', $entry->occurs_on?->format('Y-m-d')) }}"></label>
                                                                    <label>Свободно име<input name="custom_subject_name" value="{{ $editorValue('custom_subject_name', $entry->custom_subject_name) }}" maxlength="255"></label>
                                                                    <label>Бележка<textarea name="note" rows="2" maxlength="2000">{{ $editorValue('note', $entry->note) }}</textarea></label>
                                                                    <label>Поток
                                                                        <select name="student_flow_id" class="edit-flow-select">
                                                                            <option value="">Без общ поток</option>
                                                                            @foreach($studentFlows as $flow)
                                                                                @if($flow->supportsEntry($entry, $entryCoverageType))
                                                                                    <option value="{{ $flow->id }}" data-coverage-types="{{ implode(',', $flow->coverageTypes()) }}" @selected((int) $editorValue('student_flow_id', $entry->student_flow_id) === $flow->id)>{{ $flow->display_name }}</option>
                                                                                @endif
                                                                            @endforeach
                                                                        </select>
                                                                    </label>
                                                                    <label>Зала
                                                                        <select name="room_id">
                                                                            <option value="">Без зала</option>
                                                                            @foreach($rooms as $room)
                                                                                <option value="{{ $room->id }}" @selected((int) $editorValue('room_id', $entry->room_id) === $room->id)>{{ $room->name }} · {{ $room->capacity }} места</option>
                                                                            @endforeach
                                                                        </select>
                                                                    </label>
                                                                    <label class="check">
                                                                        <input type="checkbox" name="locked" value="1" @checked($reopenEditor ? (bool) old('locked', false) : $displayLocked)>
                                                                        Заключи блока
                                                                    </label>
                                                                </div>
                                                                <section class="daily-allocation-editor" style="margin-top:12px">
                                                                    <h4 style="margin:0 0 8px;font-size:12px">Разпределение в този блок</h4>
                                                                    <div class="allocation-fields-group">
                                                                        <strong>Часове по вид</strong>
                                                                        <div class="coverage-hours-grid">
                                                                            <label>Лекции
                                                                                <input type="text" inputmode="numeric" pattern="[0-9]*" name="lecture_hours" min="0" max="{{ $allocationMaxLectureHours }}" value="{{ $editorValue('lecture_hours', $allocationHoursByType['lecture']) }}" required>
                                                                            </label>
                                                                            <label>Упражнения
                                                                                <input type="text" inputmode="numeric" pattern="[0-9]*" name="exercise_hours" min="0" max="{{ $allocationMaxExerciseHours }}" value="{{ $editorValue('exercise_hours', $allocationHoursByType['exercise']) }}" required>
                                                                            </label>
                                                                            <label>Самоподготовка
                                                                                <input type="text" inputmode="numeric" pattern="[0-9]*" name="self_study_hours" min="0" max="{{ $allocationTotalHours }}" value="{{ $editorValue('self_study_hours', $allocationHoursByType['self_study']) }}" required>
                                                                            </label>
                                                                        </div>
                                                                    </div>
                                                                    <div class="allocation-fields-group" style="margin-top:8px">
                                                                        <strong>Преподаватели по вид занятие</strong>
                                                                        <div class="coverage-teacher-grid">
                                                                            <label data-coverage-teacher-field="lecture" @if($allocationHoursByType['lecture'] === 0) hidden @endif>Преподавател по лекции
                                                                                <select name="lecture_teacher_id">
                                                                                    <x-ui.teacher-options :teachers="$teachers" :selected-teacher-id="$editorValue('lecture_teacher_id', $allocationLectureTeacherId)" blank-label="Не е зададен" />
                                                                                </select>
                                                                            </label>
                                                                            <label data-coverage-teacher-field="exercise" @if($allocationHoursByType['exercise'] === 0) hidden @endif>Преподавател по упражнения
                                                                                <select name="exercise_teacher_id">
                                                                                    <x-ui.teacher-options :teachers="$teachers" :selected-teacher-id="$editorValue('exercise_teacher_id', $allocationExerciseTeacherId)" blank-label="Не е зададен" />
                                                                                </select>
                                                                            </label>
                                                                        </div>
                                                                    </div>
                                                                    @if($subjectWorkloadBalance)
                                                                        <div
                                                                            class="allocation-summary"
                                                                            data-allocation-summary
                                                                            data-plan-lecture="{{ $subjectWorkloadBalance['lecture'] }}"
                                                                            data-plan-exercise="{{ $subjectWorkloadBalance['exercise'] }}"
                                                                            data-plan-self-study="{{ $subjectWorkloadBalance['self_study'] }}"
                                                                            data-scheduled-lecture="{{ $subjectWorkloadBalance['lecture_scheduled'] }}"
                                                                            data-scheduled-exercise="{{ $subjectWorkloadBalance['exercise_scheduled'] }}"
                                                                            data-scheduled-self-study="{{ $subjectWorkloadBalance['self_study_scheduled'] }}"
                                                                            data-current-lecture="{{ $allocationHoursByType['lecture'] }}"
                                                                            data-current-exercise="{{ $allocationHoursByType['exercise'] }}"
                                                                            data-current-self-study="{{ $allocationHoursByType['self_study'] }}"
                                                                            data-occurrences="{{ $allocationOccurrences }}"
                                                                            data-cycle-occurrences="{{ $academicTerm?->cycleOccurrences((int) $entry->cycle_week) ?? 5 }}"
                                                                            data-duration="{{ $allocationTotalHours }}"
                                                                            data-is-pool="0"
                                                                        >
                                                                            <span data-summary-lecture>Лекции: по план {{ $subjectWorkloadBalance['lecture'] }} ч. · в графика за целия семестър {{ $formatAllocationHours($subjectWorkloadBalance['lecture_scheduled']) }} ч. · остават {{ $formatAllocationHours($subjectWorkloadBalance['lecture_remaining']) }} ч.</span>
                                                                            <span data-summary-exercise>Упражнения: по план {{ $subjectWorkloadBalance['exercise'] }} ч. · в графика за целия семестър {{ $formatAllocationHours($subjectWorkloadBalance['exercise_scheduled']) }} ч. · остават {{ $formatAllocationHours($subjectWorkloadBalance['exercise_remaining']) }} ч.</span>
                                                                            <span data-summary-self-study>Самоподготовка: по план {{ $subjectWorkloadBalance['self_study'] }} ч. · в графика за целия семестър {{ $formatAllocationHours($subjectWorkloadBalance['self_study_scheduled']) }} ч.</span>
                                                                            <div class="allocation-placement-list" data-scheduled-placement-details>
                                                                                <strong>Текущи блокове в графика (всички седмици):</strong>
                                                                                @foreach($coveragePlacementDetails as $coverageType => $placements)
                                                                                    <span class="allocation-placement-row">
                                                                                        {{ $coveragePlacementLabels[$coverageType] }}:
                                                                                        @forelse($placements as $placement)
                                                                                            {{ $placement['location'] }}, {{ $placement['start'] }}–{{ $placement['end'] }} ({{ $placement['hours_per_occurrence'] }} ч. × {{ $placement['occurrences'] }} занятия = {{ $formatAllocationHours($placement['semester_hours']) }} ч. за семестъра)@if(!$loop->last); @endif
                                                                                        @empty
                                                                                            няма поставени блокове
                                                                                        @endforelse
                                                                                    </span>
                                                                                @endforeach
                                                                            </div>
                                                                        </div>
                                                                    @endif
                                                                    <p class="allocation-error" data-allocation-error role="alert" hidden></p>
                                                                </section>
                                                                @if($entry->room)
                                                                    <div class="edit-form">
                                                                        <input type="hidden" name="capacity_room_id" value="{{ $entry->room->id }}">
                                                                        <label>Капацитет на {{ $entry->room->name }}
                                                                            <input type="text" inputmode="numeric" pattern="[0-9]*" name="capacity" min="1" max="1000" value="{{ $editorValue('capacity', $entry->room->capacity) }}" required>
                                                                        </label>
                                                                    </div>
                                                                @endif
                                                                </form>
                                                                @endunless
                                                                </div>
                                                                <footer class="lesson-editor-actions">
                                                                @unless($isHistoricalAcademicYear)
                                                                <form method="POST" action="{{ route('schedules.destroy', $entry) }}" onsubmit="return confirm('Блокът ще бъде преместен в пула. Незапазените промени в прозореца ще бъдат отменени. Продължаване?')">
                                                                    @csrf
                                                                    @method('DELETE')
                                                                    <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                                                                    <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                                                                    <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                                                                    <input type="hidden" name="course_year" value="{{ $courseYear }}">
                                                                    <input type="hidden" name="cycle_week" value="{{ $cycleWeek }}">
                                                                    <input type="hidden" name="week_view" value="{{ $weekView }}">
                                                                    <input type="hidden" name="card_view" value="{{ $cardView }}">
                                                                    <button class="button pool-action" type="submit">Премести в пула</button>
                                                                </form>
                                                                @if($entryFlowMergeCandidatesById->get($entry->id, false))
                                                                    <form method="POST" action="{{ route('schedules.entries.merge-flow', $entry) }}">
                                                                        @csrf
                                                                        <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                                                                        <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                                                                        <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                                                                        <input type="hidden" name="course_year" value="{{ $courseYear }}">
                                                                        <input type="hidden" name="cycle_week" value="{{ $entry->cycle_week }}">
                                                                        <input type="hidden" name="week_view" value="{{ $weekView }}">
                                                                        <input type="hidden" name="card_view" value="{{ $cardView }}">
                                                                        @php
                                                                            $matchingFlowOptions = $entryMatchingFlowOptionsById->get($entry->id, collect());
                                                                        @endphp
                                                                        @if($matchingFlowOptions->isNotEmpty())
                                                                            <label>Поток за обединяване
                                                                                <select name="student_flow_id">
                                                                                    <option value="">Създай нов поток</option>
                                                                                    @foreach($matchingFlowOptions as $flow)
                                                                                        <option value="{{ $flow->id }}">{{ $flow->display_name }}</option>
                                                                                    @endforeach
                                                                                </select>
                                                                            </label>
                                                                        @endif
                                                                        <button class="button" type="submit" onclick="return confirm('Съвместимите застъпващи се занятия ще бъдат обединени и приведени към записаните часове и зала на занятието или на съществуващия поток. Незапазените промени в прозореца няма да се използват. Продължаване?')">{{ $matchingFlowOptions->isNotEmpty() ? 'Обедини в избрания поток' : 'Обедини съвпадащите групи в поток' }}</button>
                                                                    </form>
                                                                @endif
                                                                <button class="button primary" type="submit" form="lesson-editor-{{ $entry->id }}">Запази</button>
                                                                @endunless
                                                                <button class="button" type="button" data-lesson-editor-close>Затвори</button>
                                                                </footer>
                                                            </dialog>
                                                        </div>
                                                        @endif
                                                    </x-ui.lesson-card>
                                                @empty
                                                    <div class="empty-cell">{{ $cardView === 'public' ? '—' : 'Свободен блок' }}</div>
                                                @endforelse
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-ui.table-wrap>
                    </section>
                    @endforeach

                    @unless($cardView === 'public')
                    <div class="actions schedule-actions">
                        @unless($isHistoricalAcademicYear)
                        @if($selectedGroup->curriculum_version_id)
                        <form method="POST" action="{{ route('schedules.refresh') }}">
                            @csrf
                            <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                            <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                            <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                            <input type="hidden" name="course_year" value="{{ $courseYear }}">
                            <input type="hidden" name="week_view" value="{{ $weekView }}">
                            <input type="hidden" name="card_view" value="{{ $cardView }}">
                            <button class="button" type="submit">Провери разписанието</button>
                        </form>
                        <form method="POST" action="{{ route('schedules.generate') }}" onsubmit="return confirm('Генерирането ще изгради наново непоставените занятия за този семестър. Продължаване?')">
                            @csrf
                            <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                            <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                            <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                            <input type="hidden" name="course_year" value="{{ $courseYear }}">
                            <input type="hidden" name="week_view" value="{{ $weekView }}">
                            <input type="hidden" name="card_view" value="{{ $cardView }}">
                            <button class="button primary" type="submit">Генерирай ново разписание</button>
                        </form>
                        <form method="POST" action="{{ route('schedules.optimization.preview') }}">
                            @csrf
                            <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                            <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                            <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                            <button class="button" type="submit">Предложи разпределяне от пула</button>
                        </form>
                        @endif
                        @if($selectedGroup->curriculum_version_id)
                        <form method="POST" action="{{ route('schedules.copy-previous-term') }}">
                            @csrf
                            <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                            <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                            <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                            <input type="hidden" name="course_year" value="{{ $courseYear }}">
                            <input type="hidden" name="week_view" value="{{ $weekView }}">
                            <input type="hidden" name="card_view" value="{{ $cardView }}">
                            <button class="button" type="submit" onclick="return confirm('Ще се запазят местата на съвпадащите занятия, ще се приложат текущите преподавателски възлагания, а новите занятия ще бъдат добавени в пула. Продължаване?')">Копирай предишното разписание</button>
                        </form>
                        @endif
                        @endunless
                        <form method="POST" action="{{ route('schedules.test') }}">
                            @csrf
                            <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                            <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                            <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                            <input type="hidden" name="course_year" value="{{ $courseYear }}">
                            <input type="hidden" name="week_view" value="{{ $weekView }}">
                            <input type="hidden" name="card_view" value="{{ $cardView }}">
                            <button class="button" type="submit">Тествай разписанието</button>
                        </form>
                        <span class="week-caption">Забележките и препоръките се показват след теста. Заключените занятия се запазват при генериране.</span>
                    </div>
                    @unless($selectedGroup->curriculum_version_id)
                        <p class="week-caption" style="padding:0 20px 20px">Групата няма учебен план. Добавяйте занятията ръчно.</p>
                    @endunless

                    <div class="schedule-notes">
                        @unless($isHistoricalAcademicYear)
                        <form method="POST" action="{{ route('schedules.note.update') }}" class="edit-form">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                            <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                            <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                            <input type="hidden" name="course_year" value="{{ $courseYear }}">
                            <input type="hidden" name="cycle_week" value="{{ $cycleWeek }}">
                            <input type="hidden" name="week_view" value="{{ $weekView }}">
                            <input type="hidden" name="card_view" value="{{ $cardView }}">
                            <label>Бележка към целия график<textarea name="note" rows="2" maxlength="5000">{{ $note }}</textarea></label>
                            <button class="button" type="submit">Запази бележката</button>
                        </form>

                        <details style="margin-top:16px">
                            <summary>Добави свободно занятие или корекция</summary>
                            <form method="POST" action="{{ route('schedules.entries.store') }}" class="edit-form" style="margin-top:10px">
                                @csrf
                                <input type="hidden" name="group_id" value="{{ $selectedGroup->id }}">
                                <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                                <input type="hidden" name="semester_type" value="{{ $semesterType }}">
                                <input type="hidden" name="course_year" value="{{ $courseYear }}">
                                <input type="hidden" name="week_view" value="{{ $weekView }}">
                                <input type="hidden" name="card_view" value="{{ $cardView }}">
                                <label>Седмица<select name="cycle_week">@foreach([1, 2, 3] as $week)<option value="{{ $week }}" @selected($cycleWeek === $week)>Седмица {{ $week }}</option>@endforeach</select></label>
                                <label>Дисциплина от плана (по избор)<select name="subject_id" class="manual-subject-select"><option value="">Без каталожна дисциплина</option>@foreach($curriculumSubjects as $curriculumSubject)<option value="{{ $curriculumSubject->subject_id }}">{{ $curriculumSubject->subject?->code }} · {{ $curriculumSubject->subject?->name }}</option>@endforeach</select></label>
                                <label>Наименование<input name="custom_subject_name" maxlength="255"></label>
                                <label>Ден<select name="weekday_no">@foreach($weekdays as $dayNo => $dayLabel)<option value="{{ $dayNo }}">{{ $dayLabel }}</option>@endforeach</select></label>
                                <label>Начален час<input type="time" lang="en-GB" name="start_time" value="08:00" required></label>
                                <label>Краен час<input type="time" lang="en-GB" name="end_time" value="11:45" required></label>
                                <label>Учебни часове<input type="text" inputmode="numeric" pattern="[0-9]*" name="duration_hours" min="1" max="16" value="4" required></label>
                                <label>Еднократна дата<input type="date" name="occurs_on"></label>
                                <label>Поток<select name="student_flow_id" class="manual-flow-select"><option value="">Без общ поток</option>@foreach($studentFlows as $flow)<option value="{{ $flow->id }}" data-subject="{{ $flow->subject_id }}" data-groups="{{ $flow->groups->pluck('id')->join(',') }}" data-coverage-types="{{ implode(',', $flow->coverageTypes()) }}">{{ $flow->display_name }}</option>@endforeach</select></label>
                                <label>Вид занятие<select name="coverage_type" class="manual-coverage-select"><option value="">Не е уточнен</option><option value="lecture">Лекции</option><option value="exercise">Упражнения</option><option value="self_study">Самоподготовка</option></select></label>
                                <label>Преподавател<select name="teacher_id"><x-ui.teacher-options :teachers="$teachers" blank-label="Без преподавател" /></select></label>
                                <label>Зала<select name="room_id"><option value="">Без зала</option>@foreach($rooms as $room)<option value="{{ $room->id }}">{{ $room->name }}</option>@endforeach</select></label>
                                <label class="span">Корекция / бележка<textarea name="note" rows="2" maxlength="2000"></textarea></label>
                                <button class="button primary" type="submit">Добави в графика</button>
                            </form>
                        </details>
                        @endunless
                    </div>
                    @endunless
                @else
                    <div class="empty-state">
                        <div class="symbol">▦</div>
                        <h2>Все още няма групи</h2>
                        <p>Добавете специалност, версия на учебен план, група, дисциплини и зали, за да започнете планирането.</p>
                        <a class="button primary" href="{{ route('catalog.index') }}" style="margin-top:16px">Отвори учебния каталог</a>
                    </div>
                @endif
            </section>
            @if($selectedGroup && $cardView !== 'public')
            <aside class="panel schedule-pool" id="schedule-pool" aria-label="Пул с непоставени занятия">
                <header class="schedule-pool-head">
                    <div class="pool-head-row">
                        <strong>Пул <span class="pool-count">{{ $poolEntries->count() }}</span></strong>
                        <button class="button" type="button" id="pool-collapse-toggle" aria-expanded="true" aria-controls="pool-collapsible">Сгъни</button>
                    </div>
                    <span class="week-caption">Поставени блокове: {{ $entries->count() }} · Плъзнете занятията в разписанието.</span>
                </header>
                <div class="pool-collapsible" id="pool-collapsible">
                    <div class="pool-filters">
                        <x-ui.field label="Търсене" for="pool-search" class="pool-search">
                            <input type="search" id="pool-search" placeholder="Дисциплина или преподавател" aria-label="Търси в пула">
                        </x-ui.field>
                        <x-ui.field label="Вид" for="pool-kind-filter">
                            <select id="pool-kind-filter">
                                <option value="">Всички</option>
                                <option value="lecture">Лекции</option>
                                <option value="exercise">Упражнения</option>
                                <option value="flow">Общи потоци</option>
                            </select>
                        </x-ui.field>
                        <x-ui.field label="Преподавател" for="pool-teacher-filter">
                            <select id="pool-teacher-filter">
                                <option value="">Всички</option>
                                @foreach($poolTeachers->groupBy(fn ($teacher) => filled($teacher->department) ? $teacher->department : 'Катедра не е зададена') as $departmentName => $departmentTeachers)
                                    <optgroup label="{{ $departmentName }}">
                                        @foreach($departmentTeachers as $poolTeacher)
                                            <option value="{{ mb_strtolower($poolTeacher->scheduleName()) }}">{{ $poolTeacher->scheduleName() }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                        </x-ui.field>
                        <x-ui.field label="Подреждане" for="pool-sort">
                            <select id="pool-sort">
                                <option value="desc">Повече оставащи часове</option>
                                <option value="asc">По-малко оставащи часове</option>
                            </select>
                        </x-ui.field>
                    </div>
                    <div class="schedule-pool-list" id="schedule-pool-dropzone">
                        @forelse($poolEntries as $poolGroup)
                            @php
                                $entry = $poolGroup->entry;
                                $formatPoolHours = fn (float $hours): string => rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
                                $poolBalance = $entry->subject_id ? $workloadBalances->get($entry->subject_id) : null;
                                $poolCoverageTypes = $poolGroup->coverage_types->map(fn (string $coverageType): string => match ($coverageType) {
                                    'Лекции' => 'lecture',
                                    'Упражнения' => 'exercise',
                                    'Самоподготовка' => 'self_study',
                                    default => $coverageType,
                                });
                                $normalizeCoverageType = fn (?string $coverageType): ?string => match ($coverageType) {
                                    'lecture', 'Лекции', 'лекции', 'Лекция', 'лекция' => 'lecture',
                                    'exercise', 'Упражнения', 'упражнения', 'Упражнение', 'упражнение' => 'exercise',
                                    'self_study', 'Самоподготовка', 'самоподготовка' => 'self_study',
                                    default => null,
                                };
                                $poolEntryCoverageType = $normalizeCoverageType($entry->coverage_type);
                                $poolAllocationCoverageType = $poolEntryCoverageType
                                    ?? $poolGroup->coverage_types
                                        ->map(fn (string $coverageType): ?string => $normalizeCoverageType($coverageType))
                                        ->first(fn (?string $coverageType): bool => $coverageType !== null)
                                    ?? 'lecture';
                                $poolAllocationDay = in_array((int) $entry->weekday_no, range(1, 7), true)
                                    ? (int) $entry->weekday_no
                                    : 1;
                            @endphp
                            @php
                                $poolLeadTeacherKey = ($entry->student_flow_id !== null ? 'flow:'.$entry->student_flow_id : 'group:'.$entry->group_id).':'.$entry->subject_id;
                                $poolLeadTeacher = $leadTeacherBySubject[$poolLeadTeacherKey] ?? $entry->teacher;
                                $poolLeadTeacherColor = $poolLeadTeacher?->color ?? '#F3F6F4';
                            @endphp
                            <x-ui.lesson-card class="lesson pool-entry {{ $entry->student_flow_id ? 'flow-entry' : '' }}"
                                              style="--teacher-color: {{ $poolLeadTeacherColor }}; --teacher-color-soft: {{ $poolLeadTeacherColor }}1A"
                                              draggable="{{ $isHistoricalAcademicYear ? 'false' : 'true' }}"
                                              data-entry-id="{{ $entry->id }}"
                                              data-update-url="{{ route('schedules.update', $entry) }}"
                                              data-start-time="{{ substr($entry->display_start_time, 0, 5) }}"
                                              data-end-time="{{ substr($entry->display_end_time, 0, 5) }}"
                                              data-duration-hours="{{ $entry->display_duration_hours }}"
                                              data-day-part="{{ $entry->displayDayPart() }}"
                                              data-occurs-on="{{ $entry->occurs_on?->format('Y-m-d') ?? '' }}"
                                              data-coverage-type="{{ $poolEntryCoverageType ?? '' }}"
                                              data-coverage-types="{{ $poolCoverageTypes->implode('|') }}"
                                              data-teachers="{{ $poolGroup->teachers->map(fn (string $teacher): string => mb_strtolower($teacher))->implode('|') }}"
                                              data-has-flow="{{ $entry->student_flow_id ? '1' : '0' }}"
                                              data-pool-hours="{{ $poolGroup->pool_hours }}"
                                              data-student-flow-id="{{ $entry->student_flow_id ?? '' }}"
                                              data-teacher-id="{{ $entry->teacher_id ?? '' }}"
                                              data-room-id="{{ $entry->room_id ?? '' }}"
                                              data-locked="{{ $entry->locked ? '1' : '0' }}">
                                <span class="lesson-title">{{ $entry->subject?->name ?? $entry->custom_subject_name }}</span>
                                <span class="lesson-time">
                                    {{ substr($entry->display_start_time, 0, 5) }}–{{ substr($entry->display_end_time, 0, 5) }}
                                    · {{ $entry->display_duration_hours }} уч. ч.
                                    · {{ $entry->room?->name ?? 'Без зала' }}
                                </span>
                                <span class="lesson-compact">
                                    <span class="lesson-hours">В пула: {{ $formatPoolHours($poolGroup->pool_hours) }} ч.</span>
                                    <span>{{ $poolGroup->cycle_hours }} ч./цикъл</span>
                                </span>
                                @if($entry->studentFlow)<span class="flow-marker">↔ ОБЩ ПОТОК · {{ $flowDisplayNames[$entry->student_flow_id] ?? $entry->studentFlow->name }}</span>@endif
                                @if($poolGroup->coverage_types->isNotEmpty())
                                    <span class="lesson-meta">{{ $poolGroup->coverage_types->join(' и ') }}@if($poolGroup->teachers->isNotEmpty()) · {{ $poolGroup->teachers->join(', ') }}@endif</span>
                                @endif
                                @if($poolBalance)
                                    <div class="pool-balance" aria-label="Семестриален баланс">
                                        <span>Необходими<strong>{{ $formatPoolHours((float) $poolBalance['required']) }} ч.</strong></span>
                                        <span>Поставени<strong>{{ $formatPoolHours((float) $poolBalance['scheduled']) }} ч.</strong></span>
                                        <span>Остават<strong>{{ $formatPoolHours((float) $poolBalance['remaining']) }} ч.</strong></span>
                                    </div>
                                    <table class="pool-coverage-table" aria-label="Семестриални часове по вид занятие">
                                        <thead>
                                            <tr>
                                                <th scope="col">Вид</th>
                                                <th scope="col">По план</th>
                                                <th scope="col">Поставени</th>
                                                <th scope="col">Остават</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td>Лекции</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['lecture']) }} ч.</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['lecture_scheduled']) }} ч.</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['lecture_remaining']) }} ч.</td>
                                            </tr>
                                            <tr>
                                                <td>Упражнения</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['exercise']) }} ч.</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['exercise_scheduled']) }} ч.</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['exercise_remaining']) }} ч.</td>
                                            </tr>
                                            <tr>
                                                <td>Самоподготовка</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['self_study']) }} ч.</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['self_study_scheduled']) }} ч.</td>
                                                <td>{{ $formatPoolHours((float) $poolBalance['self_study_remaining']) }} ч.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                @endif
                                <span class="lesson-meta remaining-hours">В пула: {{ $formatPoolHours($poolGroup->pool_hours) }} уч. ч.</span>
                                <span class="pool-cycle">
                                    {{ $poolGroup->cycle_hours }} учебни ч. за триседмичния цикъл
                                    @if($poolGroup->one_off_hours > 0) · {{ $poolGroup->one_off_hours }} ч. еднократни @endif
                                </span>
                                <span class="lesson-meta">
                                    {{ $poolGroup->block_count }} блока{{ $poolGroup->all_standard_blocks ? ' по 4 ч.' : '' }} · {{ $poolGroup->has_manual_blocks ? 'включва ръчно върнати занятия' : 'подготвено по учебния план' }}</span>
                                @unless($isHistoricalAcademicYear)
                                    @php
                                        $poolCurriculumSubject = $entry->subject_id
                                            ? $curriculumSubjects->firstWhere('subject_id', $entry->subject_id)
                                            : null;
                                    @endphp
                                    @if($poolCurriculumSubject)
                                        @php
                                            $poolCurriculumEditorId = 'pool-curriculum-subject-editor-'.$poolCurriculumSubject->id.'-'.$entry->id;
                                            $poolCurriculumEditorOld = old('editor_id') === $poolCurriculumEditorId;
                                            $poolCurriculumEditorValue = fn (string $name, mixed $default): mixed => $poolCurriculumEditorOld
                                                ? old($name, $default)
                                                : $default;
                                            $poolCurriculumHours = $poolCurriculumSubject->hourValues();
                                        @endphp
                                        <button class="button pool-subject-edit-trigger" type="button" data-editor-open="{{ $poolCurriculumEditorId }}">Редакция на дисциплината</button>
                                        <dialog id="{{ $poolCurriculumEditorId }}" class="ui-editor-dialog" aria-label="Редакция на {{ $poolCurriculumSubject->subject?->name }}" @if($errors->any() && $poolCurriculumEditorOld) data-reopen-editor @endif>
                                            <header class="ui-editor-dialog__header">
                                                <strong>{{ $poolCurriculumSubject->subject?->name }} · {{ $poolCurriculumSubject->course_year }} курс · семестър {{ $poolCurriculumSubject->semester_no }}</strong>
                                                <button class="button" type="button" data-editor-close aria-label="Затвори">Затвори</button>
                                            </header>
                                            <div class="ui-editor-dialog__body">
                                                <form class="curriculum-subject-editor-form" method="POST" action="{{ route('catalog.curriculum-subjects.update', $poolCurriculumSubject) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="editor_id" value="{{ $poolCurriculumEditorId }}">
                                                    <input type="hidden" name="return_to_schedule" value="1">
                                                    <input type="hidden" name="schedule_group_id" value="{{ $selectedGroup->id }}">
                                                    <input type="hidden" name="schedule_academic_year" value="{{ $academicYear }}">
                                                    <input type="hidden" name="schedule_semester_type" value="{{ $semesterType }}">
                                                    <input type="hidden" name="schedule_course_year" value="{{ $selectedGroup->course_year }}">
                                                    <input type="hidden" name="schedule_cycle_week" value="{{ $cycleWeek }}">
                                                    <input type="hidden" name="schedule_week_view" value="{{ $weekView }}">
                                                    <input type="hidden" name="schedule_card_view" value="{{ $cardView }}">
                                                    <label>Курс<input name="course_year" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="6" value="{{ $poolCurriculumEditorValue('course_year', $poolCurriculumSubject->course_year) }}" required></label>
                                                    <label>Семестър<input name="semester_no" type="text" inputmode="numeric" pattern="[0-9]*" min="1" max="12" value="{{ $poolCurriculumEditorValue('semester_no', $poolCurriculumSubject->semester_no) }}" required></label>
                                                    <label>Категория
                                                        <select name="subject_category" required>
                                                            @foreach(['mandatory' => 'Задължителна', 'elective' => 'Избираема', 'optional' => 'Факултативна'] as $value => $label)
                                                                <option value="{{ $value }}" @selected($poolCurriculumEditorValue('subject_category', $poolCurriculumSubject->subject_category) === $value)>{{ $label }}</option>
                                                            @endforeach
                                                        </select>
                                                    </label>
                                                    <label>АЗ<input name="auditorium_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ $poolCurriculumEditorValue('auditorium_hours', $poolCurriculumHours['auditorium_hours']) }}" required></label>
                                                    <label>Лекции<input name="lecture_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ $poolCurriculumEditorValue('lecture_hours', $poolCurriculumHours['lecture_hours']) }}" required></label>
                                                    <label>Упражнения<input name="exercise_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ $poolCurriculumEditorValue('exercise_hours', $poolCurriculumHours['exercise_hours']) }}" required></label>
                                                    <label>Добавена самоподготовка<input name="self_study_hours" type="text" inputmode="numeric" pattern="[0-9]*" min="0" max="1000" value="{{ $poolCurriculumEditorValue('self_study_hours', $poolCurriculumHours['self_study_hours']) }}" required></label>
                                                    <label>Форма на контрол
                                                        <select name="control_type">
                                                            <option value="" @selected(! $poolCurriculumEditorValue('control_type', $poolCurriculumHours['control_type']))>Не е зададена</option>
                                                            <option value="И" @selected($poolCurriculumEditorValue('control_type', $poolCurriculumHours['control_type']) === 'И')>Изпит (И)</option>
                                                            <option value="ТО" @selected($poolCurriculumEditorValue('control_type', $poolCurriculumHours['control_type']) === 'ТО')>Текуща оценка (ТО)</option>
                                                            <option value="П" @selected($poolCurriculumEditorValue('control_type', $poolCurriculumHours['control_type']) === 'П')>Продължаваща дисциплина (П)</option>
                                                        </select>
                                                    </label>
                                                    <button class="button primary span" type="submit">Запази промените</button>
                                                </form>
                                            </div>
                                        </dialog>
                                    @endif
                                @endunless
                            </x-ui.lesson-card>
                        @empty
                            <div class="empty-cell">Няма занятия в пула</div>
                        @endforelse
                        <div class="empty-cell" id="pool-filter-empty" hidden>Няма занятия, които отговарят на филтрите.</div>
                    </div>
                </div>
            </aside>
            @endif
        </div>
        <div id="drag-message" class="error" role="status" aria-live="polite"></div>
    </div>

    <script>
        const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
        const message = document.getElementById('drag-message');
        let draggedEntry = null;
        let editorDragLesson = null;
        const restoreEditorDrag = () => {
            if (!editorDragLesson) return;
            editorDragLesson.draggable = true;
            editorDragLesson = null;
        };
        document.addEventListener('pointerdown', (event) => {
            const target = event.target;
            if (!(target instanceof Element) || !target.closest('dialog')) return;

            const lesson = target.closest('.lesson[draggable="true"]');
            if (!lesson) return;

            restoreEditorDrag();
            editorDragLesson = lesson;
            lesson.draggable = false;
        }, true);
        window.addEventListener('pointerup', restoreEditorDrag, true);
        window.addEventListener('pointercancel', restoreEditorDrag, true);
        window.addEventListener('blur', restoreEditorDrag);
        document.querySelectorAll('.lesson[draggable="true"]').forEach((lesson) => {
            lesson.addEventListener('dragstart', (event) => {
                if (editorDragLesson === lesson) {
                    event.preventDefault();
                    return;
                }
                draggedEntry = lesson;
                message.textContent = '';
            });
        });

        document.querySelectorAll('.dropzone').forEach((zone) => {
            zone.addEventListener('dragover', (event) => {
                event.preventDefault();
                zone.classList.add('over');
            });
            zone.addEventListener('dragleave', () => zone.classList.remove('over'));
            zone.addEventListener('drop', async (event) => {
                event.preventDefault();
                zone.classList.remove('over');
                if (!draggedEntry) return;

                const editorForm = draggedEntry.querySelector('form.coverage-allocation-form');
                const field = (name) => {
                    const dataKey = name.replace(/_([a-z])/g, (_, letter) => letter.toUpperCase());
                    return editorForm?.elements.namedItem(name)?.value ?? draggedEntry.dataset[dataKey] ?? '';
                };
                const [currentStartHour, currentStartMinute] = field('start_time').split(':').map(Number);
                const [currentEndHour, currentEndMinute] = field('end_time').split(':').map(Number);
                const currentStartMinutes = currentStartHour * 60 + currentStartMinute;
                const targetStartMinutes = draggedEntry.dataset.dayPart === zone.dataset.dropPart
                    ? currentStartMinutes
                    : { morning: 8 * 60, afternoon: 13 * 60, evening: 17 * 60 }[zone.dataset.dropPart];
                const elapsedMinutes = (currentEndHour * 60 + currentEndMinute) - (currentStartHour * 60 + currentStartMinute);
                const targetEndMinutes = targetStartMinutes + elapsedMinutes;
                if (!Number.isFinite(targetStartMinutes) || !Number.isFinite(elapsedMinutes) || elapsedMinutes <= 0 || targetEndMinutes >= 24 * 60) {
                    message.textContent = 'Избраният часови диапазон не се побира в деня.';
                    return;
                }
                const formatTime = (minutes) => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
                const data = new URLSearchParams({
                    cycle_week: zone.dataset.dropWeek,
                    weekday_no: zone.dataset.dropDay,
                    day_part: zone.dataset.dropPart,
                    start_time: formatTime(targetStartMinutes),
                    end_time: formatTime(targetEndMinutes),
                    duration_hours: field('duration_hours'),
                    occurs_on: field('occurs_on'),
                    coverage_type: field('coverage_type'),
                    student_flow_id: field('student_flow_id'),
                    teacher_id: field('teacher_id'),
                    room_id: field('room_id'),
                    locked: (() => {
                        const lockedControl = editorForm?.elements.namedItem('locked');
                        return lockedControl?.type === 'checkbox'
                            ? (lockedControl.checked ? '1' : '0')
                            : (lockedControl?.value ?? field('locked'));
                    })(),
                    is_in_pool: '0',
                });
                if (draggedEntry.classList.contains('pool-entry')) {
                    data.delete('coverage_type');
                }
                try {
                    const response = await fetch(draggedEntry.dataset.updateUrl, {
                        method: 'PATCH',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: data,
                    });
                    const result = await response.json().catch(() => ({}));
                    if (response.ok) {
                        if (result.warnings?.length) {
                            message.textContent = `Промяната е запазена. Предупреждения: ${result.warnings.join(' ')}`;
                            window.setTimeout(() => window.location.reload(), 2500);
                            return;
                        }
                        window.location.reload();
                        return;
                    }
                    message.textContent = Object.values(result.errors ?? {}).flat().join(' ')
                        || result.message || `Блокът не можа да бъде поставен (HTTP ${response.status}).`;
                } catch (error) {
                    message.textContent = 'Блокът не можа да бъде поставен. Проверете връзката и опитайте отново.';
                }
            });
        });

        const poolDropzone = document.getElementById('schedule-pool-dropzone');
        if (poolDropzone) {
            const poolCards = [...poolDropzone.querySelectorAll('.pool-entry')];
            const searchInput = document.getElementById('pool-search');
            const kindFilter = document.getElementById('pool-kind-filter');
            const teacherFilter = document.getElementById('pool-teacher-filter');
            const sortSelect = document.getElementById('pool-sort');
            const filterEmptyMessage = document.getElementById('pool-filter-empty');
            const filterPool = () => {
                const search = searchInput.value.trim().toLocaleLowerCase('bg');
                const selectedKind = kindFilter.value;
                const selectedTeacher = teacherFilter.value;
                poolCards.forEach((entry) => {
                    const coverageTypes = (entry.dataset.coverageTypes ?? '').split('|');
                    const teachers = (entry.dataset.teachers ?? '').split('|');
                    const matchesSearch = entry.textContent.toLocaleLowerCase('bg').includes(search);
                    const matchesKind = !selectedKind
                        || (selectedKind === 'flow' ? entry.dataset.hasFlow === '1' : coverageTypes.includes(selectedKind));
                    const matchesTeacher = !selectedTeacher || teachers.includes(selectedTeacher);
                    entry.hidden = !matchesSearch || !matchesKind || !matchesTeacher;
                });
                filterEmptyMessage.hidden = poolCards.length === 0 || poolCards.some((entry) => !entry.hidden);
            };
            const sortPool = () => {
                const direction = sortSelect.value === 'asc' ? 1 : -1;
                [...poolCards]
                    .sort((first, second) => direction * (Number(first.dataset.poolHours) - Number(second.dataset.poolHours)))
                    .forEach((entry) => poolDropzone.append(entry));
            };
            searchInput.addEventListener('input', filterPool);
            kindFilter.addEventListener('change', filterPool);
            teacherFilter.addEventListener('change', filterPool);
            sortSelect.addEventListener('change', sortPool);
            sortPool();
            poolDropzone.addEventListener('dragover', (event) => {
                event.preventDefault();
                poolDropzone.classList.add('over');
            });
            poolDropzone.addEventListener('dragleave', () => poolDropzone.classList.remove('over'));
            poolDropzone.addEventListener('drop', async (event) => {
                event.preventDefault();
                poolDropzone.classList.remove('over');
                if (!draggedEntry || draggedEntry.classList.contains('pool-entry')) return;

                try {
                    const response = await fetch(`/schedules/${draggedEntry.dataset.entryId}/pool`, {
                        method: 'PATCH',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    });
                    const result = await response.json().catch(() => ({}));
                    if (response.ok) {
                        window.location.reload();
                        return;
                    }
                    message.textContent = Object.values(result.errors ?? {}).flat().join(' ')
                        || result.message || `Занятието не можа да бъде преместено в пула (HTTP ${response.status}).`;
                } catch (error) {
                    message.textContent = 'Занятието не можа да бъде преместено в пула. Проверете връзката и опитайте отново.';
                }
            });
        }

        const scheduleLayout = document.getElementById('schedule-layout');
        const pool = document.getElementById('schedule-pool');
        const poolCollapseToggle = document.getElementById('pool-collapse-toggle');
        if (scheduleLayout && pool && poolCollapseToggle) {
            const updatePoolCollapsedState = (isCollapsed) => {
                pool.classList.toggle('is-collapsed', isCollapsed);
                scheduleLayout.classList.toggle('pool-collapsed', isCollapsed);
                poolCollapseToggle.setAttribute('aria-expanded', String(!isCollapsed));
                poolCollapseToggle.textContent = isCollapsed ? 'Отвори' : 'Сгъни';
            };
            updatePoolCollapsedState(localStorage.getItem('schedulePoolCollapsed') === '1');
            poolCollapseToggle.addEventListener('click', () => {
                const isCollapsed = !pool.classList.contains('is-collapsed');
                updatePoolCollapsedState(isCollapsed);
                localStorage.setItem('schedulePoolCollapsed', isCollapsed ? '1' : '0');
            });
        }

        document.querySelectorAll('.manual-subject-select').forEach((subjectSelect) => {
            const form = subjectSelect.closest('form');
            const flowSelect = form.querySelector('.manual-flow-select');
            const coverageSelect = form.querySelector('.manual-coverage-select');
            const groupId = form.elements.group_id.value;
            const updateFlowOptions = () => {
                for (const option of flowSelect.options) {
                    if (option.value === '') {
                        continue;
                    }

                    const belongsToSubject = option.dataset.subject === subjectSelect.value;
                    const includesGroup = option.dataset.groups.split(',').includes(groupId);
                    const supportsCoverage = option.dataset.coverageTypes.split(',').includes(coverageSelect.value);
                    option.hidden = !belongsToSubject || !includesGroup || !supportsCoverage;
                    if (option.hidden && option.selected) {
                        flowSelect.value = '';
                    }
                }
            };

            subjectSelect.addEventListener('change', updateFlowOptions);
            coverageSelect.addEventListener('change', updateFlowOptions);
            updateFlowOptions();
        });
        document.querySelectorAll('.edit-flow-select').forEach((flowSelect) => {
            const form = flowSelect.closest('form');
            const coverageInputs = ['lecture', 'exercise'].map((type) => ({
                type,
                input: form.querySelector(`input[name="${type}_hours"]`),
            }));
            const updateFlowOptions = () => {
                const selectedTypes = coverageInputs
                    .filter(({ input }) => Number(input?.value) > 0)
                    .map(({ type }) => type);
                for (const option of flowSelect.options) {
                    if (option.value === '') {
                        continue;
                    }

                    const availableTypes = option.dataset.coverageTypes.split(',');
                    option.hidden = !selectedTypes.every((type) => availableTypes.includes(type));
                    if (option.hidden && option.selected) {
                        flowSelect.value = '';
                    }
                }
            };

            coverageInputs.forEach(({ input }) => input?.addEventListener('input', updateFlowOptions));
            updateFlowOptions();
        });
    </script>
</body>
</html>
