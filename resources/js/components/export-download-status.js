// Ignore status from a previous download of the same batch. The server
// acknowledges the current attempt independently of file generation.
export function downloadStatus(data, attempt) {
    if (data.status === 'EXPIRED') return 'expired';
    if (data.status === 'FAILED' || data.status === 'CANCELLED') return 'unavailable';
    if (data.download_attempt !== attempt) return 'waiting';
    return ({ SENT: 'sent', INTERRUPTED: 'interrupted', CLAIMED: 'claimed' })[data.download_state] || 'waiting';
}
