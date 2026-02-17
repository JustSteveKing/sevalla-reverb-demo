import './bootstrap';

document.addEventListener('DOMContentLoaded', () => {
	if (!window.Echo) {
		console.warn('Laravel Echo is not initialized yet.');
		return;
	}

	window.Echo.channel('test-channel')
		.listen('TestBroadcast', (event) => {
			console.log('Received broadcast:', event.message);
		});
});
