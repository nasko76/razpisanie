

import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.start();

document.addEventListener('dblclick', (event) => {
    const target = event.target;

    if (target instanceof HTMLInputElement && target.inputMode === 'numeric') {
        target.select();
    }
});

const formatScheduleHours = (hours) => Number.isInteger(hours)
    ? String(hours)
    : String(Number(hours.toFixed(2)));

const allocationInput = (form, coverageType) => form.querySelector(`input[name="${coverageType}_hours"]`);
const allocationValue = (form, coverageType) => Number.parseInt(allocationInput(form, coverageType)?.value ?? '0', 10) || 0;

function refreshAllocationSummary(form, showErrors = false) {
    const summary = form.querySelector('[data-allocation-summary]');
    const errorNode = form.querySelector('[data-allocation-error]');
    ['lecture', 'exercise', 'self_study'].forEach((key) => allocationInput(form, key)?.setCustomValidity(''));
    const isPool = summary?.dataset.isPool === '1';
    const weekInput = form.querySelector('select[name="cycle_week"]');
    const weekOccurrences = weekInput && summary
        ? Number(summary.dataset[`occurrencesWeek${weekInput.value}`])
        : Number(summary?.dataset.occurrences);
    const occurrences = Math.max(1, weekOccurrences || 1);
    const duration = Number(summary?.dataset.duration)
        || Number(allocationInput(form, 'lecture')?.max)
        || Number(allocationInput(form, 'exercise')?.max)
        || Number(allocationInput(form, 'self_study')?.max)
        || 0;
    const types = [
        { key: 'lecture', label: 'лекции', plan: Number(summary?.dataset.planLecture) || 0 },
        { key: 'exercise', label: 'упражнения', plan: Number(summary?.dataset.planExercise) || 0 },
    ];
    const proposed = {
        lecture: allocationValue(form, 'lecture'),
        exercise: allocationValue(form, 'exercise'),
        self_study: allocationValue(form, 'self_study'),
    };
    const current = {
        lecture: Number(summary?.dataset.currentLecture) || 0,
        exercise: Number(summary?.dataset.currentExercise) || 0,
        self_study: Number(summary?.dataset.currentSelfStudy) || 0,
    };
    const errors = [];

    types.forEach(({ key, label, plan }) => {
        const input = allocationInput(form, key);
        if (!input) {
            return;
        }

        const scheduled = Number(summary?.dataset[`scheduled${key[0].toUpperCase()}${key.slice(1)}`]) || 0;
        const scheduledWithoutBlock = Math.max(0, scheduled - (isPool ? 0 : current[key] * occurrences));
        const maximum = summary
            ? Math.max(0, Math.floor((plan - scheduledWithoutBlock) / occurrences + 0.0001))
            : Number(input.max) || duration;
        input.max = String(maximum);
        if (proposed[key] > maximum) {
            const message = maximum === 0
                ? `Всички часове по план за ${label} вече са поставени.`
                : `Максималния брой който може да въведете е ${maximum}.`;
            errors.push(message);
            input.setCustomValidity(message);
        }

        if (summary) {
            const projectedScheduled = scheduledWithoutBlock + proposed[key] * occurrences;
            const remaining = Math.max(0, plan - projectedScheduled);
            const node = summary.querySelector(`[data-summary-${key}]`);
            if (node) {
                node.textContent = `${label[0].toUpperCase()}${label.slice(1)}: по план ${formatScheduleHours(plan)} ч. · поставени ${formatScheduleHours(projectedScheduled)} ч. · остават ${formatScheduleHours(remaining)} ч.`;
            }
        }
    });

    const total = proposed.lecture + proposed.exercise + proposed.self_study;
    if (duration > 0 && total !== duration) {
        const message = `Сборът трябва да е равен на продължителността на блока: ${duration} ч.`;
        errors.push(message);
        allocationInput(form, 'self_study')?.setCustomValidity(message);
    }

    if (summary) {
        const scheduledSelfStudy = Number(summary.dataset.scheduledSelfStudy) || 0;
        const scheduledWithoutBlock = Math.max(0, scheduledSelfStudy - (isPool ? 0 : current.self_study * occurrences));
        const projectedScheduled = scheduledWithoutBlock + proposed.self_study * occurrences;
        const planSelfStudy = Number(summary.dataset.planSelfStudy) || 0;
        const projectedPlan = Math.max(0, planSelfStudy + (proposed.self_study - (isPool ? 0 : current.self_study)) * occurrences);
        const selfStudyNode = summary.querySelector('[data-summary-self-study]');
        if (selfStudyNode) {
            selfStudyNode.textContent = `Самоподготовка: по план ${formatScheduleHours(projectedPlan)} ч. · поставени ${formatScheduleHours(projectedScheduled)} ч.`;
        }
    }

    if (errorNode) {
        errorNode.textContent = [...new Set(errors)].join(' ');
        errorNode.hidden = errors.length === 0;
    }

    if (showErrors && errors.length > 0) {
        const invalidInput = form.querySelector('input[name="lecture_hours"]:invalid, input[name="exercise_hours"]:invalid, input[name="self_study_hours"]:invalid');
        invalidInput?.reportValidity();
    }

    return errors.length === 0;
}

document.querySelectorAll('.coverage-allocation-form').forEach((form) => {
    refreshAllocationSummary(form);
    form.addEventListener('input', () => refreshAllocationSummary(form));
    form.addEventListener('change', () => refreshAllocationSummary(form));
    form.addEventListener('submit', (event) => {
        if (!refreshAllocationSummary(form, true)) {
            event.preventDefault();
        }
    });
});

document.querySelectorAll('[data-lesson-editor-trigger]').forEach((trigger) => {
    const dialog = trigger.closest('.lesson')?.querySelector('dialog.lesson-editor-dialog');
    const closeButton = dialog?.querySelector('[data-lesson-editor-close]');

    trigger.addEventListener('click', () => {
        if (dialog && !dialog.open) {
            dialog.showModal();
        }
    });

    closeButton?.addEventListener('click', () => dialog.close());
    dialog?.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
});
