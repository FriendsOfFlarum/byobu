const config = require('@flarum/jest-config')({});

// @flarum/jest-config resolves only core's imports, and the tests only need Tags' modal to exist.
config.moduleNameMapper['^ext:flarum/tags/forum/components/TagDiscussionModal$'] = '<rootDir>/tests/stubs/TagDiscussionModal.js';

module.exports = config;
