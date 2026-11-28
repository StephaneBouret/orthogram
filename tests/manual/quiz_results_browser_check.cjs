// Native Chrome CDP, no added test framework. See quiz_results_lot2.md for setup.
const fs = require('node:fs');
const origin = process.env.RESULTS_TEST_ORIGIN || 'http://127.0.0.1:8803';
const cdp = process.env.RESULTS_TEST_CDP || 'http://127.0.0.1:8804';
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

(async () => {
    const tab = await fetch(`${cdp}/json/new?about:blank`, { method: 'PUT' }).then(response => response.json());
    const ws = new WebSocket(tab.webSocketDebuggerUrl);
    await new Promise(resolve => ws.addEventListener('open', resolve, { once: true }));
    let sequence = 0;
    const pending = new Map(), errors = [], external = [];
    ws.addEventListener('message', event => {
        const data = JSON.parse(event.data);
        if (data.method === 'Runtime.exceptionThrown') errors.push(data.params.exceptionDetails.exception?.description || data.params.exceptionDetails.text);
        if (data.method === 'Runtime.consoleAPICalled' && data.params.type === 'error') errors.push(data.params.args.map(arg => arg.value || arg.description).join(' '));
        if (data.method === 'Network.requestWillBeSent' && /^https?:/.test(data.params.request.url) && !data.params.request.url.startsWith(origin + '/')) external.push(data.params.request.url);
        if (data.id && pending.has(data.id)) {
            const { resolve, reject } = pending.get(data.id);
            pending.delete(data.id);
            data.error ? reject(data.error) : resolve(data.result);
        }
    });
    const send = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++sequence;
        pending.set(id, { resolve, reject });
        ws.send(JSON.stringify({ id, method, params }));
    });
    const evaluate = async expression => {
        const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        if (result.exceptionDetails) throw Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    };
    const wait = async expression => {
        for (let i = 0; i < 100; i++) {
            if (await evaluate(`Boolean(${expression})`)) return;
            await delay(150);
        }
        throw Error('Timeout: ' + expression + '\n' + errors.join('\n'));
    };
    const check = async (expression, label) => {
        if (!await evaluate(expression)) throw Error(label);
        console.log('OK ' + label);
    };
    const screenshot = async name => {
        await delay(100);
        const result = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(`var/results-${name}.png`, Buffer.from(result.data, 'base64'));
    };
    const fullScreenshot = async name => {
        await evaluate('window.scrollTo(0, 0); document.fonts.ready');
        const { cssContentSize } = await send('Page.getLayoutMetrics');
        const result = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true,
            clip: { x: 0, y: 0, width: await evaluate('document.documentElement.clientWidth'), height: cssContentSize.height, scale: 1 } });
        fs.writeFileSync(`var/${name}.png`, Buffer.from(result.data, 'base64'));
    };
    const ready = `window.resultsChart && document.querySelectorAll('main canvas').length === 3 && [...document.querySelectorAll('main canvas')].every(canvas => resultsChart.getChart(canvas)?.width > 0)`;
    try {
        await send('Page.enable');
        await send('Runtime.enable');
        await send('Network.enable');
        await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 960, deviceScaleFactor: 1, mobile: false });
        await send('Page.navigate', { url: origin + '/mes-resultats' });
        await wait(`document.querySelector('main.quiz-results') && window.Turbo`);
        await evaluate(`(async () => { window.resultsChart = (await import('chart.js')).Chart; localStorage.setItem('theme', 'light'); document.documentElement.setAttribute('data-bs-theme', 'light'); window.resultsDocumentMarker = true; return true; })()`);
        const moduleLink = "document.querySelectorAll('.results-module')[2]";
        await check(`document.querySelectorAll('.results-module').length === 8 && !document.querySelector('main canvas') && ${moduleLink}.textContent.includes('3 tests passés sur 3')`, 'grille de huit modules, compteur de Module 2');
        for (const [width, columns] of [[1366, 4], [768, 2], [390, 1], [320, 1]]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 960, deviceScaleFactor: 1, mobile: width < 500 });
            for (const theme of ['light', 'dark']) {
                await evaluate(`document.documentElement.dataset.bsTheme = '${theme}'; localStorage.setItem('theme', '${theme}')`);
                await check(`getComputedStyle(document.querySelector('.results-modules')).gridTemplateColumns.split(' ').length === ${columns} && document.documentElement.scrollWidth <= document.documentElement.clientWidth`, `grille ${width}px ${theme} : ${columns} colonne(s), sans débordement`);
                if (width === 1366 && theme === 'dark') await fullScreenshot('mes-resultats-grille');
            }
        }
        const title = "document.querySelector('.results-module h2')";
        await evaluate(`window.originalTitle = ${title}.textContent; ${title}.textContent = 'Les fondamentaux de l’orthographe et les particularités grammaticales'`);
        await check(`${title}.offsetHeight > 2 * parseFloat(getComputedStyle(${title}).lineHeight) && ${title}.scrollWidth <= ${title}.clientWidth && document.documentElement.scrollWidth <= document.documentElement.clientWidth`, 'titre long lisible à 320 px');
        await evaluate(`${title}.textContent = originalTitle`);
        const openMenu = async () => {
            await evaluate("document.querySelector('.navbar-toggler').click()");
            await wait("document.querySelector('#navbarColor04').classList.contains('show')");
        };
        await openMenu();
        await check(`!!document.querySelector('.navbar li:has(a[href="/ma-formation"]) + li:has(a[href="/mes-resultats"]) + li:has(a[href="/entrainement"]) + li a[href="/mon-abonnement"]')`, 'ordre des quatre onglets dans le menu mobile');
        const trainingTab = 'document.querySelector(\'.navbar a[href="/entrainement"]\')';
        const resultsTab = 'document.querySelector(\'.navbar a[href="/mes-resultats"]\')';
        await check(`${trainingTab}.querySelector('span[aria-hidden="true"]')?.textContent.trim() === '🎯' && ${trainingTab}.textContent.trim() === '🎯 Entraînement'`, 'cible décorative avant le nom Entraînement');
        await evaluate(`${trainingTab}.click()`);
        await wait(`document.querySelector('.training-home') && ${trainingTab}.matches('.active[aria-current="page"]') && !${resultsTab}.matches('.active, [aria-current]')`);
        await openMenu();
        await evaluate(`${resultsTab}.click()`);
        await wait(`document.querySelector('.results-modules') && ${resultsTab}.matches('.active[aria-current="page"]') && !${trainingTab}.matches('.active, [aria-current]')`);
        console.log('OK état actif à l’aller et au retour entre Mes résultats et Entraînement à 320 px');
        await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 960, deviceScaleFactor: 1, mobile: false });
        await evaluate("document.querySelectorAll('.results-module')[1].focus()");
        await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', windowsVirtualKeyCode: 9 });
        await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', windowsVirtualKeyCode: 9 });
        await check(`${moduleLink} === document.activeElement && ${moduleLink}.matches(':focus-visible') && getComputedStyle(${moduleLink}).outlineStyle === 'solid'`, 'focus clavier visible sur la carte Module 2');
        const moduleUrl = await evaluate(`${moduleLink}.href`);
        await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', windowsVirtualKeyCode: 13 });
        await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', windowsVirtualKeyCode: 13 });
        await wait(ready);
        await check(`document.querySelector('h1').textContent === 'Mes résultats — Module 2' && document.querySelectorAll('article').length === 3 && window.resultsDocumentMarker`, 'activation clavier avec Turbo et trois fiches dédiées');
        await fullScreenshot('mes-resultats-module-2');
        await evaluate('history.back()');
        await wait(`document.querySelector('.results-module') && Object.keys(resultsChart.instances).length === 0`);
        await evaluate(`${moduleLink}.click()`);
        await wait(ready);
        await send('Page.reload');
        await wait(`!window.resultsDocumentMarker && document.querySelector('article') && location.href === ${JSON.stringify(moduleUrl)}`);
        await evaluate(`(async () => { window.resultsChart = (await import('chart.js')).Chart; window.resultsDocumentMarker = true; localStorage.setItem('theme', 'light'); document.documentElement.dataset.bsTheme = 'light'; })()`);
        await wait(ready);
        await check(`JSON.stringify([...document.querySelectorAll('main canvas')].map(c => resultsChart.getChart(c).data.datasets[0].data)) === '[[0,2],[1,1],[2,0]]'`, 'anneaux 0 / 50 / 100 %, valeurs exactes');
        await check(`Object.values(resultsChart.instances).length === 3`, 'une instance UX par canvas');
        await check(`[...document.querySelectorAll('main canvas')].every(c => c.getAttribute('aria-label') && document.getElementById(c.getAttribute('aria-describedby'))?.textContent.includes('incorrecte'))`, 'noms accessibles et légendes HTML');
        await check(`[...document.querySelectorAll('main canvas')].every(c => resultsChart.getChart(c).data.datasets[0].backgroundColor[0] === getComputedStyle(c).getPropertyValue('--results-correct').trim())`, 'couleurs CSS résolues avant rendu');
        await check(`resultsChart.getChart(document.querySelectorAll('main canvas')[0]).getDatasetMeta(0).data[0].circumference === 0 && resultsChart.getChart(document.querySelectorAll('main canvas')[2]).getDatasetMeta(0).data[1].circumference === 0`, 'aucun secteur artificiel à 0 et 100 %');
        await check(`document.documentElement.scrollWidth <= innerWidth`, 'ordinateur sans débordement');
        await screenshot('desktop-light');
        await evaluate(`document.querySelector('[data-action="theme#toggle"]').click()`);
        await wait(`document.documentElement.dataset.bsTheme === 'dark' && resultsChart.getChart(document.querySelector('main canvas')).data.datasets[0].backgroundColor[0] === '#78b99c'`);
        await screenshot('desktop-dark');
        console.log('OK thème sombre et mise à jour des anneaux');
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
        await delay(200);
        await check(`document.documentElement.scrollWidth <= innerWidth`, 'mobile sans débordement');
        await check(`[...document.querySelectorAll('.results-actions .btn')].every(button => button.getBoundingClientRect().height >= 44)`, 'boutons mobiles accessibles');
        await screenshot('mobile-dark');
        await evaluate(`document.querySelector('.navbar-toggler').click()`);
        await wait(`document.querySelector('#navbarColor04').classList.contains('show')`);
        await evaluate(`document.querySelector('[data-action="theme#toggle"]').click(); document.querySelector('.navbar-toggler').click()`);
        await wait(`document.documentElement.dataset.bsTheme === 'light' && !document.querySelector('#navbarColor04').classList.contains('show')`);
        await screenshot('mobile-light');
        for (const width of [320, 768, 1024]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 768 });
            await delay(200);
            for (const theme of ['light', 'dark']) {
                await evaluate(`document.documentElement.dataset.bsTheme = '${theme}'`);
                await check(`document.documentElement.scrollWidth <= document.documentElement.clientWidth && [...document.querySelectorAll('.results-ring canvas')].every(c => resultsChart.getChart(c).width === 96)`, `${width}px ${theme} : anneaux visibles sans débordement`);
            }
        }
        for (let cycle = 0; cycle < 2; cycle++) {
            await evaluate(`document.querySelector('main a[href*="/tentatives/"]').click()`);
            await wait(`location.pathname.includes('/tentatives/') && document.querySelector('main details') && Object.keys(resultsChart.instances).length === 0`);
            await check(`window.resultsDocumentMarker === true`, 'navigation Turbo réelle et destruction des graphiques au départ');
            await evaluate('history.back()');
            await wait(`location.href === ${JSON.stringify(moduleUrl)} && ${ready}`);
            await check(`Object.keys(resultsChart.instances).length === 3`, 'retour Turbo sans canvas ni instance doublés');
        }
        if (errors.length) throw Error('Console: ' + errors.join('\n'));
        // Existing global address autocomplete imports this CDN before our page runs.
        const unexpected = external.filter(url => !/^https:\/\/unpkg\.com\/@googlemaps\/extended-component-library@0\.6(?:\.|$)/.test(url));
        if (unexpected.length) throw Error('Ressources externes inattendues: ' + unexpected.join('\n'));
        console.log('OK aucune erreur console, graphiques servis localement');
        if (external.length) console.log('NOTE import Google Maps préexistant : ' + [...new Set(external)].join(', '));
    } finally {
        ws.close();
        await fetch(`${cdp}/json/close/${tab.id}`);
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
