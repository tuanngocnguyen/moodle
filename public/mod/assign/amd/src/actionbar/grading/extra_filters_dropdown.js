// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

import {getDropdownDialog} from 'core/local/dropdown/dialog';
import {getString} from 'core/str';
import {prefetchStrings} from 'core/prefetch';
import Notification from 'core/notification';

/**
 * Module for the extra filters dropdown on the submissions page.
 *
 * @module     mod_assign/actionbar/grading/extra_filters_dropdown
 * @copyright  2024 Mihail Geshoski <mihail@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const MAX_PLACEHOLDER = '__MAX__';

prefetchStrings('mod_assign', ['gradefilterrangeinvalid', 'gradefilteroutofrange']);

let rangeInvalidMessage = '';
let outOfRangeMessage = '';
getString('gradefilterrangeinvalid', 'mod_assign').then((message) => {
    rangeInvalidMessage = message;
    return message;
}).catch(Notification.exception);
getString('gradefilteroutofrange', 'mod_assign', MAX_PLACEHOLDER).then((message) => {
    outOfRangeMessage = message;
    return message;
}).catch(Notification.exception);

/** @constant {Object} The object containing the relevant selectors. */
const Selectors = {
    extraFiltersDropdown: '.dropdown.extrafilters',
    extraFiltersClose: 'a[data-action="close"]',
    suspendedParticipantsFilterCheckbox: 'input[type="checkbox"][name="suspendedparticipantsfilter"]',
    suspendedParticipantsFilterHidden: 'input[type="hidden"][name="suspendedparticipantsfilter"]',
    gradeFilterElements: '[name^="gradefilter_"]',
    gradeFilterGte: '[name="gradefilter_greater_than_or_equal"]',
    gradeFilterLte: '[name="gradefilter_less_than_or_equal"]',
    gradeFilterCheckbox: 'input[type="checkbox"][name^="gradefilter_"][name$="_enabled"]',
};

/**
 * Register event listeners for the extra filters dropdown.
 *
 * @param {DropdownDialog} extraFiltersDropdown The dropdown dialog instance.
 */
const registerEventListeners = (extraFiltersDropdown) => {
    const dropdownElement = extraFiltersDropdown.getElement();

    // Click event listener to the extra filters dropdown element.
    dropdownElement.addEventListener('click', e => {
        // The target is the 'Close' button.
        if (e.target.closest(Selectors.extraFiltersClose)) {
            e.preventDefault();
            extraFiltersDropdown.setVisible(false);
        }
    });

    // Change event listener to the extra filters dropdown element.
    dropdownElement.addEventListener('change', e => {
        const suspendedParticipantsFilterCheckbox = e.target.closest(Selectors.suspendedParticipantsFilterCheckbox);
        // The target is the 'Suspended participants' filter checkbox.
        if (suspendedParticipantsFilterCheckbox) {
            // The 'Suspended participants' filter uses a hidden input and a checkbox. The hidden input is used to
            // submit '0' as a workaround when the checkbox is unchecked since unchecked checkboxes are not submitted
            // with the form. Therefore, we need to enable or disable the hidden input based on the checkbox state.
            const suspendedParticipantsFilterHidden = suspendedParticipantsFilterCheckbox.parentNode
                .querySelector(Selectors.suspendedParticipantsFilterHidden);
            suspendedParticipantsFilterHidden.disabled = suspendedParticipantsFilterCheckbox.checked;
        }

        const gradeFilterCheckbox = e.target.closest(Selectors.gradeFilterCheckbox);
        if (gradeFilterCheckbox) {
            const {hidden, input} = getGradeFilterElements(gradeFilterCheckbox);
            hidden.disabled = gradeFilterCheckbox.checked;
            input.disabled = !gradeFilterCheckbox.checked;
            if (gradeFilterCheckbox.checked) {
                if (input.tagName === 'SELECT' && input.selectedIndex === -1) {
                    input.selectedIndex = 0;
                }
                input.focus();
            }
        }

        if (e.target.closest(Selectors.gradeFilterElements)) {
            validateGradeFilterRange(extraFiltersDropdown);
        }
    });

    // Input event listener to clear or update validity as the user types.
    dropdownElement.addEventListener('input', e => {
        if (e.target.closest(Selectors.gradeFilterElements)) {
            validateGradeFilterRange(extraFiltersDropdown, false);
        }
    });

    let isSubmitting = false;

    // Submit event listener to the extra filters dropdown form.
    const form = dropdownElement.querySelector('form');
    if (form) {
        form.addEventListener('submit', e => {
            if (!validateGradeFilterRange(extraFiltersDropdown)) {
                e.preventDefault();
                return;
            }
            isSubmitting = true;
        });
    }

    // Reset submission state when the dropdown is shown.
    dropdownElement.addEventListener('show.bs.dropdown', () => {
        isSubmitting = false;
    });

    // Event listener triggered upon hiding of the dropdown.
    dropdownElement.addEventListener('hide.bs.dropdown', () => {
        if (isSubmitting) {
            return;
        }
        // Restore the filters to their applied values once the dropdown is closed.
        restoreAppliedFilters(extraFiltersDropdown);
    });
};

/**
 * Restores the filters in the dropdown to their applied values for the current page.
 *
 * @param {DropdownDialog} extraFiltersDropdown The dropdown dialog instance.
 */
const restoreAppliedFilters = (extraFiltersDropdown) => {
    const dropdownElement = extraFiltersDropdown.getElement();
    const form = dropdownElement.querySelector('form');
    if (!form) {
        return;
    }

    form.reset();

    const suspendedParticipantsFilterCheckbox = dropdownElement
        .querySelector(Selectors.suspendedParticipantsFilterCheckbox);
    if (suspendedParticipantsFilterCheckbox) {
        const suspendedParticipantsFilterHidden = suspendedParticipantsFilterCheckbox.parentNode
            .querySelector(Selectors.suspendedParticipantsFilterHidden);
        if (suspendedParticipantsFilterHidden) {
            suspendedParticipantsFilterHidden.disabled = suspendedParticipantsFilterCheckbox.checked;
        }
    }

    const gradeFilterCheckboxes = dropdownElement.querySelectorAll(Selectors.gradeFilterCheckbox);
    gradeFilterCheckboxes.forEach((checkbox) => {
        const {hidden, input} = getGradeFilterElements(checkbox);
        if (hidden) {
            hidden.disabled = checkbox.checked;
        }
        if (input) {
            input.disabled = !checkbox.checked;
        }
    });

    dropdownElement.querySelectorAll(Selectors.gradeFilterElements).forEach((field) => {
        setGradeFilterError(field, false);
    });
};

/**
 * Get the hidden and value elements that accompany a grade filter checkbox.
 *
 * @param {HTMLInputElement} checkbox The grade filter enabled checkbox.
 * @returns {{hidden: HTMLInputElement, input: HTMLElement}}
 */
const getGradeFilterElements = (checkbox) => ({
    hidden: checkbox.parentNode.querySelector(`input[type="hidden"][name="${checkbox.name}"]`),
    input: checkbox.parentNode.querySelector(`[name="${checkbox.name.replace(/_enabled$/, '')}"]`),
});

/**
 * Show or clear the error state (red border, icon and supporting text) on a grade filter field.
 *
 * @param {HTMLElement} field The field to update.
 * @param {boolean} hasError Whether the field is in error.
 * @param {string} [message=''] The error message.
 */
const setGradeFilterError = (field, hasError, message = '') => {
    const feedback = field.parentNode.querySelector('[data-region="grade-filter-error"]');
    field.classList.toggle('is-invalid', hasError);
    if (hasError && feedback) {
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', feedback.id);
    } else {
        field.removeAttribute('aria-invalid');
        field.removeAttribute('aria-describedby');
    }
    if (feedback) {
        feedback.textContent = message;
        feedback.classList.toggle('d-none', !hasError);
    }
};

/**
 * Check whether a numeric grade filter field holds a value outside its allowed range.
 *
 * @param {HTMLInputElement} field The grade filter value field.
 * @returns {boolean} True if the field is enabled and its value is out of range.
 */
const isOutOfRange = (field) => {
    if (field.disabled || field.tagName !== 'INPUT' || field.value === '') {
        return false;
    }
    const value = Number(field.value);
    return value < Number(field.min) || value > Number(field.max);
};

/**
 * Validate the grade filter fields: each value must be within the allowed range, and the 'less than or equal' grade
 * must not be less than the 'greater than or equal' grade when both filters are enabled.
 *
 * @param {DropdownDialog} extraFiltersDropdown The dropdown dialog instance.
 * @param {boolean} [report=true] Whether to move focus to the first invalid field.
 * @returns {boolean} True if valid, false otherwise.
 */
const validateGradeFilterRange = (extraFiltersDropdown, report = true) => {
    const element = extraFiltersDropdown.getElement();
    const gte = element.querySelector(Selectors.gradeFilterGte);
    const lte = element.querySelector(Selectors.gradeFilterLte);
    if (!gte || !lte) {
        return true;
    }
    const invalidFields = [];
    [gte, lte].forEach((field) => {
        if (isOutOfRange(field)) {
            setGradeFilterError(field, true, outOfRangeMessage.replace(MAX_PLACEHOLDER, field.max));
            invalidFields.push(field);
        } else {
            setGradeFilterError(field, false);
        }
    });
    if (!invalidFields.includes(gte) && !invalidFields.includes(lte) && !gte.disabled && !lte.disabled &&
            gte.value !== '' && lte.value !== '' && Number(lte.value) < Number(gte.value)) {
        setGradeFilterError(lte, true, rangeInvalidMessage);
        invalidFields.push(lte);
    }
    if (invalidFields.length > 0) {
        if (report) {
            invalidFields[0].focus();
        }
        return false;
    }
    return true;
};

/**
 * Initialize module.
 */
export const init = () => {
    const extraFiltersDropdown = getDropdownDialog(Selectors.extraFiltersDropdown);
    if (extraFiltersDropdown) {
        registerEventListeners(extraFiltersDropdown);
    }
};
