export function validCvUploadFile(file, maxBytes) {
    return !file || (/\.(xls|xlsx|xlsm)$/i.test(file.name) && file.size <= maxBytes);
}
