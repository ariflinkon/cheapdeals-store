(function () {
  var box = document.querySelector('[data-calc=boundary]'); if (!box) return;
  var bn = function (n) { return String(n).replace(/\d/g, function (d) { return '০১২৩৪৫৬৭৮৯'[d]; }); };
  var get = function (k) { return +box.querySelector('[data-i=' + k + ']').value; };
  var put = function (k, t) { box.querySelector('[data-o=' + k + ']').textContent = t; };
  var run = function () {
    var feet = get('len') * get('mov') * 1.5;
    put('len', bn(get('len')) + ' ফুট'); put('mov', bn(get('mov')) + ' হাত');
    put('area', bn((feet / 435.6).toFixed(2)) + ' শতক'); put('how', bn(Math.round(feet)) + ' বর্গফুট (১ হাত = ১.৫ ফুট)');
  };
  box.addEventListener('input', run); run();
})();
