// The points of the g and x chips (Tag.scss) are drawn by pseudo-elements next to the body of the chip. On a fractional
// pixel, which a zoom or a display scale gives, a point that only touches the body leaves a light line between the two.
import {test} from '@playwright/test'
import {TARGET, call, expect, open} from './helpers'

const SCALES = [1, 1.1, 1.25, 1.33, 1.5, 1.75, 2, 2.2, 3]

/** How far the color around each joint of a point and its body gets from the color of the body, in the pixels drawn. */
const jointContrast = async (page, scale) => {
  const line = page.locator(`${TARGET} .cm-line`).first()
  const png = (await line.screenshot()).toString('base64')
  return page.evaluate(
    async ([data, ratio, selector]) => {
      const image = new Image()
      image.src = `data:image/png;base64,${data}`
      await image.decode()
      const canvas = document.createElement('canvas')
      canvas.width = image.width
      canvas.height = image.height
      const context = canvas.getContext('2d')
      context.drawImage(image, 0, 0)
      const lineEl = document.querySelector(selector)
      const origin = lineEl.getBoundingClientRect()
      const pixel = (x, y) => [
        ...context.getImageData(
          Math.floor((x - Math.floor(origin.left)) * ratio),
          Math.floor((y - Math.floor(origin.top)) * ratio),
          1,
          1,
        ).data,
      ]
      const contrast = {}
      for (const chip of lineEl.querySelectorAll('.tag')) {
        const {left, right, top, height} = chip.getBoundingClientRect()
        const y = top + height / 2
        const joints = []
        if (chip.matches('.tag-close, .tag-selfclosed')) joints.push([left, 1])
        if (chip.matches('.tag-open, .tag-selfclosed')) joints.push([right, -1])
        for (const [joint, inwards] of joints) {
          const body = pixel(joint + inwards * 1.5, y)
          let most = 0
          // from 4px out on the point to 1px in on the body
          for (let d = -4; d <= 1; d += 0.25 / ratio) {
            const [r, g, b] = pixel(joint + inwards * d, y)
            most = Math.max(
              most,
              Math.abs(r - body[0]),
              Math.abs(g - body[1]),
              Math.abs(b - body[2]),
            )
          }
          const side = inwards === 1 ? 'left' : 'right'
          contrast[`${chip.textContent} ${side} ${joint}`] = most
        }
      }
      return contrast
    },
    [png, scale, `${TARGET} .cm-line`],
  )
}

for (const scale of SCALES) {
  test.describe(`at a scale of ${scale}`, () => {
    test.use({deviceScaleFactor: scale})

    test('no line shows between the points of a chip and its body', async ({
      page,
    }) => {
      await open(page)
      await call(
        page,
        'setValue',
        'ab<g id="1">cde</g> f<x id="2"/>ghi<x id="3"/> jk<g id="4">l</g>',
      )
      const contrast = await jointContrast(page, scale)
      expect(Object.keys(contrast)).toHaveLength(8)
      for (const [joint, most] of Object.entries(contrast))
        expect(most, joint).toBeLessThan(12)
    })
  })
}
