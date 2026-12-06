// uitklappen van lessen die niet in hun blok passen
//
// when the mouse is on a lesson (.blok in #rooster) whose content does not
// fit, a copy of the lesson is shown at its natural size (at least the size
// of the original); the copy is placed so that the mouse is at the same
// relative position in the copy as in the original:
//
//   fx = (mouse x - original left) / original width     (0 ... 1)
//   copy left = mouse x - fx * copy width                (same for y)
//
// so when the mouse is at a corner (or edge) of the original, the same
// corner (edge) of the copy is under the mouse: you leave the copy exactly
// when you leave the original, and the copy never covers the place the mouse
// moves to; the mouse is always on the copy, so links in it can be clicked
// (moving the mouse pans the copy, every point of the copy can be reached)
$(function () {
	var copy = null;	// the expanded copy (jQuery) or null
	var orig = null;	// rectangle of the original in page coordinates
	var base = null;	// page coordinates of the container of the copy
	var W = 0, H = 0;	// size of the copy

	function close() {
		if (copy) copy.remove();
		copy = null;
	}

	function rect(el) {
		var r = el.getBoundingClientRect();
		return { left: r.left + window.pageXOffset, top: r.top + window.pageYOffset,
			width: r.width, height: r.height };
	}

	// place the copy for a mouse position, close it if the mouse left the original
	function place(x, y) {
		var fx = (x - orig.left)/orig.width;
		var fy = (y - orig.top)/orig.height;
		if (fx < 0 || fx > 1 || fy < 0 || fy > 1) {
			close();
			return false;
		}
		copy.css({ left: (x - fx*W - base.left) + 'px', top: (y - fy*H - base.top) + 'px' });
		return true;
	}

	function open(el, x, y) {
		close();
		var container = $(el).closest('#rooster');
		orig = rect(el);
		// absolute positions are relative to the padding box (inside the border)
		base = rect(container[0]);
		base.left += container[0].clientLeft;
		base.top += container[0].clientTop;
		// the copy lives in the same container, so the same CSS applies
		copy = $(el).clone().addClass('uitgeklapt').removeAttr('style').css({
			position: 'absolute', left: 0, top: 0, height: 'auto',
			width: 'max-content',
			'min-width': orig.width + 'px', 'min-height': orig.height + 'px',
			'max-width': Math.max(orig.width, 0.4*window.innerWidth) + 'px'
		}).appendTo(container);
		W = copy.outerWidth();
		H = copy.outerHeight();
		// it fits, no need to expand
		if (W <= orig.width + 1 && H <= orig.height + 1) {
			close();
			return;
		}
		place(x, y);
	}

	$(document).on('mouseenter', '#rooster .blok:not(.uitgeklapt)', function (e) {
		open(this, e.pageX, e.pageY);
	});

	$(document).on('mousemove', function (e) {
		if (copy) place(e.pageX, e.pageY);
	});

	// the page changes under a fixed mouse: start over
	$(window).on('scroll resize', close);
	$(document).on('mouseleave', close);
});
