/**
 * jsdom has no ResizeObserver; DataViews measures its layout with one.
 */
class ResizeObserverStub {
	observe(): void {}

	unobserve(): void {}

	disconnect(): void {}
}

( globalThis as unknown as { ResizeObserver: unknown } ).ResizeObserver =
	ResizeObserverStub;
