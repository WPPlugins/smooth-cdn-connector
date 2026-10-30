(function (window) {
  'use strict';

  var plupload = window.plupload;
  if (!plupload) return;

  // Use Plupload's standard error event; WordPress owns all error rendering.
  plupload.addFileFilter('smoothbundle_limits', function (rules, file, done) {
    var extension = String(file.name || '').split('.').pop().toLowerCase();
    var rule = rules.default;
    (rules.types || []).some(function (candidate) {
      if (candidate.extensions.indexOf(extension) === -1) return false;
      rule = candidate;
      return true;
    });
    if (rule && file.size > rule.size) {
      this.trigger('Error', {code: plupload.FILE_SIZE_ERROR, message: rule.message, file: file});
      done(false);
      return;
    }
    done(true);
  });
})(window);
