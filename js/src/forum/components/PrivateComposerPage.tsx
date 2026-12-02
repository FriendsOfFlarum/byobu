import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import type Mithril from 'mithril';
import ItemList from 'flarum/common/utils/ItemList';
import Group from 'flarum/common/models/Group';
import User from 'flarum/common/models/User';

export default class PrivateComposerPage extends Page {
  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);

    this.configComposer();
  }

  configComposer() {
    if (!app.session.user) {
      setTimeout(() => app.modal.show(() => import('flarum/forum/components/LogInModal')), 500);
      return m.route.set('/');
    }

    const params = m.route.param();
    const recipients = new ItemList<User | Group>();

    recipients.add(`users:${app.session.user.id()}`, app.session.user);

    const redirect = params.redirect;
    const target = redirect ? (redirect.startsWith('/') ? redirect : app.route(redirect)) : app.route('byobuPrivate');

    setTimeout(async () => {
      // Asked here rather than on the target page, whose oninit would close the question.
      const discard = await app.composer.confirmExit();

      // Leaving while the question is open answers no; don't override where the user went.
      if (!app.current.matches(PrivateComposerPage)) return;

      m.route.set(target);

      if (!discard) {
        app.composer.show();
        return;
      }

      // As load() does for a visible composer: unmount the old body now, or Mithril reuses one of the same class.
      app.composer.clear();
      m.redraw.sync();

      const composerProps = {
        user: app.session.user,
        recipients: recipients,
        originalContent: null,
        originalTitle: params.title,
      };

      if (params.content) {
        composerProps.originalContent = params.content;
      }

      if (params.recipientUsers) {
        params.recipientUsers.split(',').forEach((u: string) => {
          const su = app.store.getById<User>('users', u);
          if (!su) return;
          recipients.add(`users:${u}`, su);
        });
      }

      if (params.recipientGroups) {
        params.recipientGroups.split(',').forEach((g: string) => {
          const sg = app.store.getById<Group>('groups', g);
          if (!sg) return;
          recipients.add(`groups:${g}`, sg);
        });
      }

      await app.composer.load(
        () =>
          import('flarum/forum/components/DiscussionComposer').then(() => {
            return import('../pages/discussions/PrivateDiscussionComposer');
          }),
        composerProps
      );

      app.composer.show();
    }, 0);
  }

  view() {
    return <div />;
  }
}
