export function downloadStatus(data, attempt) {
    if (data.status === 'EXPIRED') return 'expired';
    if (data.status === 'FAILED' || data.status === 'CANCELLED') return 'unavailable';
    if (data.download_attempt !== attempt) return 'waiting';
    return ({ SENT: 'sent', INTERRUPTED: 'interrupted', CLAIMED: 'claimed' })[data.download_state] || 'waiting';
}
