// the day view (index.php?dy=1..5) on small screens and navigation:
// - on a small screen a schedule without dy is shown as one day (autoDay,
//   set by index.php: today if it is in the week, otherwise monday); dy=0
//   asks for the whole week explicitly
// - swiping left/right on the schedule and the arrow keys go to the
//   next/previous day (or week), the links #vorige and #volgende
$(function () {
	var rooster = document.getElementById('rooster');
	if (!rooster) return;

	if (typeof autoDay != 'undefined' && autoDay > 0 &&
			window.matchMedia('(max-width: 700px)').matches) {
		var params = new URLSearchParams(location.search);
		if (!params.has('dy')) {
			params.set('dy', autoDay);
			location.replace('?' + params.toString());
			return;
		}
	}

	function go(id) {
		var a = document.getElementById(id);
		if (a && a.href) location.href = a.href;
	}

	var x0 = null, y0 = null;
	rooster.addEventListener('touchstart', function (e) {
		if (e.touches.length != 1) { x0 = null; return; }
		x0 = e.touches[0].clientX;
		y0 = e.touches[0].clientY;
	}, { passive: true });
	rooster.addEventListener('touchend', function (e) {
		if (x0 === null) return;
		var dx = e.changedTouches[0].clientX - x0;
		var dy = e.changedTouches[0].clientY - y0;
		x0 = null;
		// a clear horizontal swipe
		if (Math.abs(dx) > 60 && Math.abs(dx) > 2*Math.abs(dy)) go(dx < 0 ? 'volgende' : 'vorige');
	}, { passive: true });

	document.addEventListener('keydown', function (e) {
		if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
		var tag = e.target.tagName;
		// not while typing (but the empty search box, that has the focus)
		if (tag == 'SELECT' || tag == 'TEXTAREA') return;
		if (tag == 'INPUT' && (e.target.id != 'q' || e.target.value != '')) return;
		if (e.key == 'ArrowLeft') go('vorige');
		else if (e.key == 'ArrowRight') go('volgende');
	});
});
