import {useCallback, useEffect, useRef, useState} from 'react'
import {getSocketAuthToken} from '../api/loginUser'
import {io} from 'socket.io-client'

// Object to represent connection states
// Events dispatched to their handlers without being kept in state: a bulk action sends them in batches
// of up to 100 segments, and storing each one would re-render the listener for nothing
const STATELESS_EVENTS = new Set([
  'segments_updated',
  'segment_issues_updated',
  'bulk_action_completed',
  'job_room_revoked',
])

// The reason socket.io gives when the server closed the socket: the client does not reconnect by
// itself after it
const SERVER_DISCONNECT = 'io server disconnect'

export const ConnectionStates = {
  CONNECTING: 'CONNECTING',
  OPEN: 'OPEN',
  CLOSED: 'CLOSED',
  ERROR: 'ERROR',
}

const useSocketLayer = (
  connectionParams,
  options,
  isAuthenticated,
  eventHandlers = {},
) => {
  // State variables to manage connection status, error, event source, and received event data
  const [connectionState, setConnectionState] = useState(
    ConnectionStates.CONNECTING,
  )
  const [connectionError, setConnectionError] = useState(null)
  const [eventSource, setEventSource] = useState(null)
  const [eventData, setEventData] = useState({})

  const retryingInterval = useRef()
  // Set when the connection drops: the retry timer clears retryingInterval before it reconnects, so
  // that ref cannot tell a reconnection from the first connection
  const wasDisconnected = useRef(false)
  // Set when the server revoked the job room, or closed the socket, which it does right after: the
  // next token tells whether the page password still opens the job
  const jobRoomRevoked = useRef(false)

  const dispatchEventNotification = (type, payload) => {
    const event = new CustomEvent(type, {detail: payload})
    document.dispatchEvent(event)
  }

  const connect = () => {
    getSocketAuthToken({jobId: options.jobId, jobPassword: options.jobPassword})
      .then((response) => {
        if (jobRoomRevoked.current) {
          jobRoomRevoked.current = false
          // Once per revocation: the socket still connects, with its user room only
          if (options.jobId && options.jobPassword && !response.jobRoom) {
            eventHandlers['job_room_lost']?.()
          }
        }
        connectUnderlyingSocket({
          'x-token': response.token,
          'x-uuid': options.uuidV4,
          'x-userid': options.userId,
          'x-jobid': options.jobId,
          'x-projectid': options.projectId,
        })
      })
      .catch((error) => {
        console.log('Token error', error)
        reconnect()
      })
  }

  const reconnect = () => {
    // A retry after a failed first connection counts too: the page loaded its segments before the
    // socket was up, so writes made meanwhile were missed
    wasDisconnected.current = true
    eventHandlers['disconnected'] ? eventHandlers['disconnected']() : null
    // Attempt to reconnect every 5 seconds
    if (!retryingInterval.current) {
      retryingInterval.current = setTimeout(() => {
        console.log('Reconnecting...')
        clearTimeout(retryingInterval.current)
        retryingInterval.current = null
        connect() // Reconnect
      }, 2000)
    }
  }

  const connectUnderlyingSocket = (extraHeaders) => {
    const socket = io(connectionParams.source, {
      path: connectionParams.path,
      reconnection: false, // manually handle reconnections
      extraHeaders: extraHeaders,
      transports: ['websocket', 'polling'],
      auth: extraHeaders,
    })

    setEventSource(socket) // Set the EventSource instance
    socket.on('connect', () => {
      setConnectionState(ConnectionStates.OPEN) // Update state to OPEN when connection is established
      setConnectionError(null) // Reset the error on successful connection
      if (retryingInterval.current) {
        clearTimeout(retryingInterval.current) // Clear the timeout if it was active
        retryingInterval.current = null
      }
      if (wasDisconnected.current) {
        wasDisconnected.current = false
        eventHandlers['reconnected'] ? eventHandlers['reconnected']() : null
      }
    })

    // CLIENT CODE: The server has forcefully disconnected the socket with socket.disconnect(),
    // the client will not try to reconnect and, you need to manually call socket.connect().
    socket.on('disconnect', function (reason) {
      if (reason === SERVER_DISCONNECT) jobRoomRevoked.current = true
      reconnect()
    })

    socket.on('connect_error', (error) => {
      /*
       * connect_error
       * This event is fired when:
       *
       *  - the low-level connection cannot be established
       *  - the connection is denied by the server in a middleware function
       *
       * In the first case, the Socket will automatically try to reconnect, after a given delay.
       * In the latter case, you need to manually reconnect. You might need to update the credentials.
       *
       * Since we cannot distinguish between the two cases, we manually handle the reconnections
       *
       */
      setConnectionState(ConnectionStates.CLOSED) // Update state to CLOSED on error
      setConnectionError(error) // Store the error
      console.error('Socket connection error:', error)
      reconnect()
    })

    // Add listener for the message event
    socket.on('message', (event) => {
      try {
        const parsedData = event.data // Parse the incoming JSON message
        const {_type: eventIdentifier} = parsedData // Extract event identifier and data
        if (eventIdentifier === 'job_room_revoked')
          jobRoomRevoked.current = true

        if (!STATELESS_EVENTS.has(eventIdentifier)) {
          setEventData((prevData) => ({
            ...prevData,
            [eventIdentifier]: parsedData, // Use the event identifier as the key
          }))
        }

        // Check if the eventIdentifier matches any of the provided event handlers
        if (eventHandlers[eventIdentifier]) {
          eventHandlers[eventIdentifier](parsedData) // Call the associated handler with the data
        }
        dispatchEventNotification(eventIdentifier, parsedData)
        // Log the raised event (optional)
      } catch (error) {
        console.error('Error parsing message:', error) // Handle parsing errors
      }
    })
  }

  useEffect(() => {
    if (isAuthenticated) {
      connect() // Initialize the connection if authenticated
    } else {
      // Cleanup: close the connection if the user is not authenticated
      if (eventSource) {
        eventSource.close() // Close the EventSource
        setEventSource(null) // Reset the eventSource state
      }
      setConnectionState(ConnectionStates.CLOSED) // Set state to CLOSED
    }

    // Cleanup: close the connection on unmount
    return () => {
      if (eventSource) {
        eventSource.close() // Close the EventSource
      }
      if (retryingInterval.current) {
        clearTimeout(retryingInterval.current) // Clear the timeout
      }
    }
  }, [isAuthenticated]) // Reconnect if authentication state changes

  const closeConnection = useCallback(() => {
    if (eventSource) {
      eventSource.close() // Close the EventSource
      setEventSource(null) // Reset the eventSource state
      retryingInterval.current = undefined // Reset the retry value when manually closing the connection
    }
  }, [eventSource])

  // Return the connection state, error, close function, and received event data
  return {
    connectionState,
    connectionError,
    closeConnection,
    eventData,
  }
}

export default useSocketLayer
