// put the labels of the time axis at the right height: the line of a label
// (its top in the CSS) must go through the middle of the lowercase letters,
// half the x-height above the baseline; CSS has no unit for the baseline, so
// it is measured here once (all labels have the same font size) and given to
// the CSS as --tijdlabel-shift (see #rooster.tijden .tijdlabel)
$(function () {
	var label = $('#rooster .tijdlabel').first();
	if (!label.length) return;

	// an empty inline-block sits with its bottom on the baseline
	var base = $('<span style="display: inline-block; width: 0; height: 0;"></span>').appendTo(label);
	var ex = $('<span style="position: absolute; width: 0; height: 1ex;"></span>').appendTo(label);

	// both rectangles are moved by the same transform, so the difference is exact
	var baseline = base[0].getBoundingClientRect().top - label[0].getBoundingClientRect().top;
	var xheight = ex[0].getBoundingClientRect().height;
	base.remove();
	ex.remove();

	$('#rooster')[0].style.setProperty('--tijdlabel-shift', (xheight/2 - baseline) + 'px');
});
