import test from 'node:test';
import assert from 'node:assert/strict';
import { validCvUploadFile } from '../../resources/js/components/cv-upload-file.js';

test('CV accepts all three Excel extensions up to the configured limit', () => {
    const limit = 2 * 1024 * 1024;
    for (const extension of ['xls', 'xlsx', 'xlsm', 'XLS', 'XLSX', 'XLSM']) {
        assert.equal(validCvUploadFile({ name: `mapping.${extension}`, size: limit }, limit), true);
        assert.equal(validCvUploadFile({ name: `mapping.${extension}`, size: limit + 1 }, limit), false);
        assert.equal(validCvUploadFile({ name: `mapping.${extension}`, size: 1025 }, 1024), false);
    }
    for (const name of ['mapping.csv', 'mapping.xlsb', 'mapping.xlsm.exe', 'mappingxlsx']) {
        assert.equal(validCvUploadFile({ name, size: 100 }, limit), false);
    }
    assert.equal(validCvUploadFile(undefined, limit), true); // required handles an empty selection
});
