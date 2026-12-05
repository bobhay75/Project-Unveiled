(() => {
  const $ = selector => document.querySelector(selector);
  const $$ = selector => [...document.querySelectorAll(selector)];
  const fields = ['title', 'hook', 'body', 'cta', 'destination_url', 'hashtags'];
  const chapterDestination = () => `/book/read/${$('[name="chapter"]')?.value || 'chapter-01.html'}`;
  const selectedDestination = () => $('[name="goal"]')?.value === 'revenue'
    ? '/campaigns/the-accuser/'
    : chapterDestination();

  function update() {
    fields.forEach(name => {
      const input = $(`[name="${name}"]`);
      const preview = $(`[data-preview="${name}"]`);
      if (input && preview) preview.textContent = input.value.trim();
    });
    const destination = $('[data-preview="destination_url"]');
    if (destination) destination.textContent = selectedDestination();
    const platform = $('[name="platform"]');
    if (platform) $('[data-preview="platform"]').textContent = platform.options[platform.selectedIndex].text;
    const count = [
      $('[name="hook"]')?.value,
      $('[name="body"]')?.value,
      $('[name="cta"]')?.value
    ].join('\n\n').length;
    $('[data-char-count]').textContent = String(count);
  }

  $$('input,textarea,select').forEach(element => element.addEventListener('input', update));
  $$('select').forEach(element => element.addEventListener('change', update));

  const templates = {
    questions: {
      title: 'Truth Is Not Afraid of Questions',
      hook: 'What if honest questions are not a threat to faith—but part of finding truth?',
      body: 'Project Unveiled invites readers to examine faith, history, and religious systems without surrendering love for God or Jesus.',
      cta: 'Read Chapter One free:',
      goal: 'read'
    },
    love: {
      title: 'By Love. That Is the Test.',
      hook: 'Jesus said His disciples would be known by their love—not their branding.',
      body: 'Project Unveiled examines the distance between the way of love and the systems that sometimes wear its name.',
      cta: 'Read the free book:',
      goal: 'read'
    },
    costume: {
      title: 'Kingdom or Costume?',
      hook: 'A religious appearance can survive even after love, truth, and restoration have been pushed aside.',
      body: 'Project Unveiled asks a direct question: are we following the living way of Jesus, or protecting the costume built around it?',
      cta: 'Examine the evidence:',
      goal: 'engage'
    },
    veil: {
      title: 'Who Hung the Veil Back Up?',
      hook: 'The veil was torn. Why do so many systems still stand between people and God?',
      body: 'Project Unveiled follows the history, traditions, and power structures that shaped what many people inherited as Christianity.',
      cta: 'Begin reading free:',
      goal: 'read'
    },
    accuser: {
      title: 'The Accuser: Truth Without Condemnation',
      hook: 'If accusing God’s children is associated with the work of the adversary, why are we so quick to accuse one another?',
      body: 'Project Unveiled examines the difference between correction and condemnation. Accountability protects people and addresses what happened. Condemnation turns somebody’s failure into entertainment and declares a life beyond redemption. Read the message, then choose your next honest step: begin free, get the complete $7 study bundle, request a custom script, or support the work.',
      cta: 'Read The Accuser and choose your next step:',
      goal: 'revenue',
      campaign_slug: 'the-accuser-revenue',
      content_label: 'campaign-studio-revenue',
      hashtags: '#ProjectUnveiled #TheAccuser #TruthInLove #TearTheVeil'
    }
  };

  $$('[data-template]').forEach(button => button.addEventListener('click', () => {
    const template = templates[button.dataset.template];
    if (!template) return;
    Object.entries(template).forEach(([name, value]) => {
      const field = $(`[name="${name}"]`);
      if (field) field.value = value;
    });
    update();
  }));
  update();
})();
