import type { Meta, StoryObj } from '@storybook/html';
import { definePattern } from '@pdrittenhouse/storybook-addon-twig-wordpress';
export default {
  title: 'Molecules/Design notice',
  ...definePattern('@molecules/design-notice/_design-notice.tpl.twig', {
    notice_id: 'story-notice',
    notice_label: 'Details',
    notice_details: 'Synthetic detail text',
    notice_tone: 'emerald',
  }),
} satisfies Meta;
type Story = StoryObj;
export const Default: Story = {};
