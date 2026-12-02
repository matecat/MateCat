import React from 'react'

const WrapperLoader = () => {
  const overlayLoaderStyle = {
    position: 'absolute',
    left: 0,
    top: 0,
    background: 'color-mix(in srgb, var(--color-white) 60%, transparent)',
    width: '100%',
    height: '100%',
    zIndex: 999,
  }
  const loaderStyle = {
    left: '50%',
    top: '50%',
    transform: 'translate(-50%)',
    display: 'block',
  }
  return (
    <div className="overlayLoader" style={overlayLoaderStyle}>
      <div className="loader" style={loaderStyle}></div>
    </div>
  )
}

export default WrapperLoader
