document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('video[data-src]').forEach(function (video) {
    var src = video.getAttribute('data-src');
    var kind = video.getAttribute('data-kind');
    if (!src) return;
    if (kind === 'hls' && video.canPlayType('application/vnd.apple.mpegurl')) {
      video.src = src;
      return;
    }
    if (kind === 'hls' && window.Hls && window.Hls.isSupported()) {
      var hls = new window.Hls();
      hls.loadSource(src);
      hls.attachMedia(video);
      hls.on(window.Hls.Events.ERROR, function (_event, data) {
        if (data && data.fatal) {
          var note = document.createElement('p');
          note.className = 'slate';
          note.textContent = 'The picture could not be opened. Check the playback link.';
          video.replaceWith(note);
        }
      });
      return;
    }
    video.src = src;
  });
});
