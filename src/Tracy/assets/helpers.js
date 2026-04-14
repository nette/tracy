
function init() {
	// fixes DNA-106639 "Close tabs created for opening external apps" since Opera 99
	if (navigator.userAgent.includes('OPR/')) {
		document.addEventListener(
			'click',
			(e) => {
				Tracy.retarget(e).closest('a[href^="editor:"]')?.setAttribute('target', '_blank');
			},
			true,
		);
	}
}


let Tracy = window.Tracy = window.Tracy || {};
let nonce = document.currentScript?.nonce;

// returns the real event target even when the event crossed a shadow DOM boundary
Tracy.retarget = (e) => e.composedPath()[0] ?? e.target;

// converts HTML to nodes, styles get the nonce before the browser checks them
Tracy.createFragment = (html) => {
	let template = document.createElement('template');
	template.innerHTML = html;
	if (nonce) {
		template.content.querySelectorAll('style').forEach((style) => style.setAttribute('nonce', nonce));
	}
	return template.content;
};

// runs inline scripts of content inserted as HTML, the browser ignores them
Tracy.activate = (elem) => {
	elem.querySelectorAll('script').forEach((script) => {
		if ((!script.hasAttribute('type') || script.type === 'text/javascript' || script.type === 'application/javascript') && !script.tracyEvaluated) {
			let document = script.ownerDocument, window = document.defaultView;
			let Tracy = window.Tracy = window.Tracy || {}; // the bundle is not loaded yet in the window of a panel
			let dolly = document.createElement('script');
			dolly.textContent = script.textContent;
			let prev = Tracy.currentPanel;
			Tracy.currentPanel = script.closest('.tracy-panel, .tracy-section-panel');
			(document.body || document.documentElement).appendChild(dolly);
			Tracy.currentPanel = prev;
			dolly.remove();
			script.tracyEvaluated = true;
		}
	});
};

if (!Tracy.helpers) {
	init();
	Tracy.helpers = true;
}
