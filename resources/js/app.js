

import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.start();

document.addEventListener('dblclick', (event) => {
    const target = event.target;

    if (target instanceof HTMLInputElement && target.inputMode === 'numeric') {
        target.select();
    }
});

document.addEventListener('click', (event) => {
    const target = event.target;
    if (!(target instanceof Element)) {
        return;
    }

    const trigger = target.closest('[data-editor-open]');
    if (trigger) {
        const dialog = document.getElementById(trigger.dataset.editorOpen);
        if (dialog instanceof HTMLDialogElement && !dialog.open) {
            dialog.showModal();
        }
        return;
    }

    const closeButton = target.closest('[data-editor-close]');
    if (closeButton) {
        closeButton.closest('dialog')?.close();
    }
});

document.querySelectorAll('dialog.ui-editor-dialog').forEach((dialog) => {
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    if (dialog.hasAttribute('data-reopen-editor')) {
        const errorSource = document.querySelector('[data-editor-error-source]');
        const dialogBody = dialog.querySelector('.ui-editor-dialog__body');
        if (errorSource && dialogBody) {
            dialogBody.prepend(errorSource.cloneNode(true));
        }
        dialog.showModal();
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
    const previousOccurrences = Math.max(1, weekOccurrences || 1);
    const occurrenceDate = form.querySelector('input[name="occurs_on"]');
    const occurrences = occurrenceDate
        ? (occurrenceDate.value ? 1 : Math.max(1, Number(summary?.dataset.cycleOccurrences) || previousOccurrences))
        : previousOccurrences;
    const duration = Number(form.querySelector('input[name="duration_hours"]')?.value)
        || Number(summary?.dataset.duration)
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
        const teacherField = form.querySelector(`[data-coverage-teacher-field="${key}"]`);
        const teacherSelect = teacherField?.querySelector('select');
        if (teacherField) {
            teacherField.hidden = proposed[key] === 0;
        }
        if (teacherSelect) {
            teacherSelect.disabled = proposed[key] === 0;
        }
        if (!input) {
            return;
        }

        const scheduled = Number(summary?.dataset[`scheduled${key[0].toUpperCase()}${key.slice(1)}`]) || 0;
        const scheduledWithoutBlock = Math.max(0, scheduled - (isPool ? 0 : current[key] * previousOccurrences));
        const maximum = summary
            ? Math.max(0, Math.floor((plan - scheduledWithoutBlock) / occurrences + 0.0001))
            : Number(input.max) || duration;
        input.max = String(maximum);
        if (proposed[key] > maximum) {
            const message = maximum === 0
                ? `Всички часове по план за ${label} вече са поставени.`
                : `Според оставащите часове по план тук може да зададете най-много ${maximum} ч.`;
            errors.push(message);
            input.setCustomValidity(message);
        }

        if (summary) {
            const projectedScheduled = scheduledWithoutBlock + proposed[key] * occurrences;
            const remaining = Math.max(0, plan - projectedScheduled);
            const node = summary.querySelector(`[data-summary-${key}]`);
            if (node) {
                node.textContent = `${label[0].toUpperCase()}${label.slice(1)}: по план ${formatScheduleHours(plan)} ч. · в графика за целия семестър ${formatScheduleHours(projectedScheduled)} ч. · остават ${formatScheduleHours(remaining)} ч.`;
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
        const scheduledWithoutBlock = Math.max(0, scheduledSelfStudy - (isPool ? 0 : current.self_study * previousOccurrences));
        const projectedScheduled = scheduledWithoutBlock + proposed.self_study * occurrences;
        const planSelfStudy = Number(summary.dataset.planSelfStudy) || 0;
        const projectedPlan = Math.max(0, planSelfStudy + proposed.self_study * occurrences - (isPool ? 0 : current.self_study * previousOccurrences));
        const selfStudyNode = summary.querySelector('[data-summary-self-study]');
        if (selfStudyNode) {
            selfStudyNode.textContent = `Самоподготовка: по план ${formatScheduleHours(projectedPlan)} ч. · в графика за целия семестър ${formatScheduleHours(projectedScheduled)} ч.`;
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
    const startTimeInput = form.querySelector('input[name="start_time"]');
    const endTimeInput = form.querySelector('input[name="end_time"]');
    const durationInput = form.querySelector('input[name="duration_hours"]');
    const timeToMinutes = (value) => {
        const [hours, minutes] = (value ?? '').split(':').map(Number);
        return Number.isInteger(hours) && Number.isInteger(minutes) ? hours * 60 + minutes : null;
    };
    const syncDurationFromTime = () => {
        const startMinutes = timeToMinutes(startTimeInput?.value);
        const endMinutes = timeToMinutes(endTimeInput?.value);
        if (startMinutes === null || endMinutes === null || endMinutes <= startMinutes) {
            return;
        }

        durationInput.value = String(Math.min(16, Math.max(1, Math.ceil((endMinutes - startMinutes - 15) / 60))));
    };
    const syncEndTimeFromDuration = () => {
        const startMinutes = timeToMinutes(startTimeInput?.value);
        const duration = Number(durationInput?.value);
        if (startMinutes === null || !Number.isInteger(duration) || duration < 1 || duration > 16) {
            return;
        }

        const endMinutes = startMinutes + duration * 60 - 15;
        if (endMinutes >= 24 * 60) {
            return;
        }

        endTimeInput.value = `${String(Math.floor(endMinutes / 60)).padStart(2, '0')}:${String(endMinutes % 60).padStart(2, '0')}`;
    };

    refreshAllocationSummary(form);
    form.addEventListener('input', (event) => {
        if (event.target === startTimeInput || event.target === endTimeInput) {
            syncDurationFromTime();
        }
        refreshAllocationSummary(form);
    });
    form.addEventListener('change', (event) => {
        if (event.target === durationInput) {
            syncEndTimeFromDuration();
        } else if (event.target === startTimeInput || event.target === endTimeInput) {
            syncDurationFromTime();
        }
        refreshAllocationSummary(form);
    });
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
    dialog?.addEventListener('close', () => {
        if (dialog.hasAttribute('data-reopen-editor')) {
            window.location.reload();
            return;
        }
        const form = dialog.querySelector('.coverage-allocation-form');
        form?.reset();
        if (form) {
            refreshAllocationSummary(form);
            allocationInput(form, 'lecture')?.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
    dialog?.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
    if (dialog?.hasAttribute('data-reopen-editor')) dialog.showModal();
});

const subjectList = document.querySelector('[data-subject-list]');
const subjectSearch = document.querySelector('[data-subject-search]');
if (subjectList && subjectSearch) {
    const subjectCards = Array.from(subjectList.querySelectorAll(':scope > [data-subject-filter]'));
    const searchStatus = document.createElement('p');
    searchStatus.className = 'help';
    searchStatus.setAttribute('aria-live', 'polite');
    subjectList.before(searchStatus);
    const updateSubjectSearch = () => {
        const query = subjectSearch.value.trim().toLocaleLowerCase('bg');
        const letterCount = Array.from(query).filter((character) => /\p{L}/u.test(character)).length;
        const shouldFilter = letterCount >= 3;
        let visibleCount = 0;
        subjectCards.forEach((card) => {
            const matches = !shouldFilter || card.dataset.subjectFilter.includes(query);
            card.classList.toggle('catalog-item-hidden', !matches);
            visibleCount += Number(matches);
        });
        searchStatus.textContent = letterCount > 0 && letterCount < 3
            ? `Въведете поне 3 букви за филтриране. Показани ${visibleCount} дисциплини.`
            : shouldFilter
                ? `Намерени дисциплини: ${visibleCount}.`
                : `Показани дисциплини: ${visibleCount}.`;
    };
    subjectSearch.addEventListener('input', updateSubjectSearch);
    updateSubjectSearch();
}
