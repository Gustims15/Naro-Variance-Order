import test from 'node:test';
import assert from 'node:assert/strict';
import { createPickerSelection } from '../../resources/js/components/export-multi-picker.js';

test('multiple CVs remain unique and can be deselected individually', () => {
    const state = createPickerSelection();
    state.setOptions([1, 2, 3]);
    state.toggle(1, true); state.toggle(2, true); state.toggle(1, true);
    assert.deepEqual(state.ids(), [1, 2]);
    state.toggle(1, false);
    assert.deepEqual(state.ids(), [2]);
});
test('select all and clear work without selecting unavailable CVs', () => {
    const state = createPickerSelection();
    state.setOptions([1, 1, 2]); state.all(); state.toggle(9, true);
    assert.deepEqual(state.ids(), [1, 2]);
    state.clear(); assert.deepEqual(state.ids(), []);
});
test('scope changes preserve valid selections and remove stale CVs', () => {
    const state = createPickerSelection();
    state.setOptions([1, 2]); state.all(); state.setOptions([2, 3]);
    assert.deepEqual(state.ids(), [2]);
    state.setOptions([]); assert.deepEqual(state.ids(), []);
});
test('preferred customer selection retains the empty-means-all contract', () => {
    const state = createPickerSelection();
    state.setOptions([1, 2], [2]); assert.deepEqual(state.ids(), [2]);
    state.clear(); assert.deepEqual(state.ids(), []);
    state.setOptions([1, 2], [9]); assert.deepEqual(state.ids(), []);
});
