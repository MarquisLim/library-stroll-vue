export function reserveExample(hybrid, attributes, slots) {
    const firstTen = [...new Set(hybrid)].slice(0, 10)
    const added = [...new Set(attributes)].filter(id => !firstTen.includes(id)).slice(0, slots)
    return [...firstTen.slice(0, 6), ...added, ...firstTen.slice(6)].slice(0, 10)
}

export function qualificationExample(states) {
    if (states.includes('contradicted')) return 'contradicted'
    return states.every(state => state === 'supported') ? 'confirmed' : 'unverified'
}

export function teachingScores(gains, k, otherReciprocals) {
    const prefix = gains.slice(0, k)
    const first = prefix.findIndex(gain => gain === 3)
    const full = prefix.filter(gain => gain === 3).length
    const pool = gains.filter(gain => gain === 3).length
    const dcg = list => list.reduce((score, gain, index) => score + gain / Math.log2(index + 2), 0)
    const ideal = dcg([...gains].sort((left, right) => right - left).slice(0, k))
    const reciprocals = [first < 0 ? 0 : 1 / (first + 1), ...otherReciprocals]
    return {
        precision: full / k,
        recall: pool > 0 ? full / pool : null,
        mrr: reciprocals.reduce((sum, rank) => sum + rank, 0) / reciprocals.length,
        ndcg: ideal > 0 ? dcg(prefix) / ideal : null,
    }
}
