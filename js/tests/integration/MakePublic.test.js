import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import DiscussionControls from 'flarum/forum/utils/DiscussionControls';
import forumExtenders from '../../src/forum/extend';
import discussionExtenders from '../../src/forum/extenders/Discussion';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  forumExtenders.forEach((extender) => extender.extend(app, { name: 'fof-byobu', exports: {} }));
  discussionExtenders();

  flarum.extensions['flarum-tags'] = {};
});

afterEach(() => {
  jest.restoreAllMocks();
});

function privateDiscussion() {
  app.store.pushPayload({
    data: {
      type: 'discussions',
      id: '1',
      attributes: { title: 'Secret', isPrivateDiscussion: true, canMakePublic: true },
      relationships: { recipientUsers: { data: [{ type: 'users', id: '1' }] } },
    },
  });

  const discussion = app.store.getById('discussions', '1');
  discussion.save = jest.fn(() => Promise.resolve(discussion));

  return discussion;
}

async function makePublic(discussion, settled) {
  await DiscussionControls.moderationControls(discussion).get('transform-public').attrs.onclick();
  // The tag picker is loaded and the discussion saved after the click handler returns.
  for (let i = 0; i < 50 && !settled(); i++) await new Promise((resolve) => setTimeout(resolve, 10));
}

test('asks before choosing tags, then makes the discussion public with them', async () => {
  const discussion = privateDiscussion();
  const tags = [{ id: () => '2' }];
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(app.modal, 'show').mockImplementation((modal, attrs) => {
    expect(discussion.save).not.toHaveBeenCalled();
    attrs.resolve(tags);
  });

  await makePublic(discussion, () => discussion.save.mock.calls.length > 0);

  expect(app.confirm).toHaveBeenCalledWith(expect.objectContaining({ message: app.translator.trans('fof-byobu.forum.confirm.make_public') }));
  expect(app.modal.show).toHaveBeenCalledWith(expect.any(Function), expect.objectContaining({ discussion }));
  expect(discussion.save).toHaveBeenCalledWith({ relationships: { recipientUsers: [], recipientGroups: [], tags }, public: '1' });
});

test('leaves the discussion private, without asking for tags, when the user cancels', async () => {
  const discussion = privateDiscussion();
  jest.spyOn(app, 'confirm').mockResolvedValue(false);
  jest.spyOn(app.modal, 'show');

  await makePublic(discussion, () => false);

  expect(app.modal.show).not.toHaveBeenCalled();
  expect(discussion.save).not.toHaveBeenCalled();
});
