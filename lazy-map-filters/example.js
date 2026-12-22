'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');

/** Start the map once and render the most recent result set. */
function createLazyMap({initialResults, loadMap}) {
	let latestResults = initialResults;
	let map;
	let initialization;

	return {
		start() {
			initialization ??= Promise.resolve()
				.then(loadMap)
				.then(loadedMap => {
					loadedMap.setMarkers(latestResults);
					map = loadedMap;
				});

			return initialization;
		},

		setResults(results) {
			latestResults = results;
			map?.setMarkers(results);
		},
	};
}

/** Start when visible, or immediately if observation is unavailable. */
function startMapOnVisibility(element, controller, {
	Observer = globalThis.IntersectionObserver,
	onError = console.error,
} = {}) {
	if (!Observer) {
		void controller.start().catch(onError);
		return;
	}

	const observer = new Observer((entries, watcher) => {
		if (entries.some(entry => entry.target === element && entry.isIntersecting)) {
			watcher.unobserve(element);
			void controller.start().catch(onError);
		}
	});
	observer.observe(element);
}

/** Replace IntersectionObserver for a single element in the test. */
function fakeViewport() {
	let emit;
	let observed;
	return {
		Observer: class {
			constructor(callback) {
				emit = isIntersecting => callback([{target: observed, isIntersecting}], this);
			}
			observe(element) { observed = element; }
			unobserve(element) { assert.equal(observed, element); observed = undefined; }
		},
		show(isIntersecting) { emit(isIntersecting); },
		isObserved(element) { return observed === element; },
	};
}

function pendingMap() {
	let finish;
	const loaded = new Promise(resolve => { finish = resolve; });
	const frames = [];
	return {
		loaded,
		frames,
		finish() {
			finish({setMarkers(results) { frames.push([...results]); }});
		},
	};
}

test('loads on visibility and uses filters applied before and during startup', async () => {
	const viewport = fakeViewport();
	const element = {};
	const sdk = pendingMap();
	let loadCalls = 0;
	const controller = createLazyMap({
		initialResults: ['all listings'],
		loadMap: () => { loadCalls++; return sdk.loaded; },
	});

	startMapOnVisibility(element, controller, {Observer: viewport.Observer});
	viewport.show(false);
	controller.setResults(['studio']);
	await Promise.resolve();
	assert.equal(loadCalls, 0);
	assert.equal(viewport.isObserved(element), true);

	viewport.show(true);
	await Promise.resolve();
	assert.equal(loadCalls, 1);
	assert.equal(viewport.isObserved(element), false);
	assert.deepEqual(sdk.frames, []);

	controller.setResults(['villa']);
	const ready = controller.start();
	sdk.finish();
	await ready;
	assert.deepEqual(sdk.frames, [['villa']]);

	controller.setResults(['townhouse']);
	await controller.start();
	assert.deepEqual(sdk.frames, [['villa'], ['townhouse']]);
	assert.equal(loadCalls, 1);
});

test('a filter applied before startup is used when the map first renders', async () => {
	const sdk = pendingMap();
	const controller = createLazyMap({initialResults: ['all listings'], loadMap: () => sdk.loaded});

	controller.setResults(['studio']);
	const ready = controller.start();
	sdk.finish();
	await ready;

	assert.deepEqual(sdk.frames, [['studio']]);
});

test('an empty result set received during startup replaces the initial markers', async () => {
	const sdk = pendingMap();
	const controller = createLazyMap({initialResults: ['studio'], loadMap: () => sdk.loaded});

	const ready = controller.start();
	controller.setResults([]);
	sdk.finish();
	await ready;

	assert.deepEqual(sdk.frames, [[]]);
});
