export async function exportPng(render, caption, credits) {
    const canvas = document.createElement('canvas');
    const width = canvas.width = 1920;
    const height = canvas.height = 1080;
    const context = canvas.getContext('2d');
    const padding = 32;
    const lineHeight = 24;
    context.font = '18px sans-serif';

    const lines = [...caption, ...credits.map(credit => [credit.author, credit.source, credit.licence].join(' · '))]
        .flatMap(text => {
            const wrapped = [];
            let line = '';
            for (const word of text.split(/\s+/)) {
                if (line && context.measureText(line + ' ' + word).width > width - 2 * padding) {
                    wrapped.push(line);
                    line = '';
                }
                line += (line ? ' ' : '') + word;
            }
            return [...wrapped, line];
        });
    const sceneHeight = height - 2 * padding - lineHeight * lines.length;
    if (sceneHeight < 360) throw new Error('Podpisy zasobów nie mieszczą się w kadrze. Zmniejsz liczbę różnych zasobów.');
    render(width, sceneHeight, source => context.drawImage(source, 0, 0));
    context.fillStyle = '#f5f2eb';
    context.fillRect(0, sceneHeight, width, height - sceneHeight);
    context.fillStyle = '#172d29';
    lines.forEach((line, index) => context.fillText(line, padding, sceneHeight + padding + index * lineHeight, width - 2 * padding));
    return new Promise((resolve, reject) => canvas.toBlob(blob => {
        if (blob?.size) resolve(blob);
        else reject(new Error('Nie udało się zakodować pliku PNG.'));
    }, 'image/png'));
}
